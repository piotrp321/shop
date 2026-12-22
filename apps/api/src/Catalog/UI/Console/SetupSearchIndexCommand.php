<?php

declare(strict_types=1);

namespace App\Catalog\UI\Console;

use App\Catalog\Application\Port\SearchIndexMaintenance;
use App\Catalog\Application\Port\SearchIndexRebuildLock;
use App\Catalog\Application\Port\SearchRebuildRuns;
use App\Catalog\Application\Search\AsyncProductSearchIndexRebuild;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'catalog:search-index:setup', description: 'Creates the product search alias and index if missing and checks their state (warns about an index built from another definition).')]
final readonly class SetupSearchIndexCommand
{
    public function __construct(
        private SearchIndexMaintenance $maintenance,
        private SearchIndexRebuildLock $lock,
        #[Autowire('%kernel.environment%')]
        private string $environment,
        private SearchRebuildRuns $runs,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Delete the alias and all its indexes, then create them again (refused in prod)')]
        bool $recreate = false,
    ): int {
        if ($recreate && \in_array($this->environment, ['prod', 'profiler'], true)) {
            $io->error('--recreate deletes the search index and is refused in prod. Use catalog:reindex to rebuild it.');

            return Command::FAILURE;
        }

        if (!$this->lock->tryAcquire()) {
            return $this->whileARebuildRuns($io, $recreate);
        }

        try {
            if ($recreate) {
                $this->maintenance->recreate();
                $io->success('The search index was recreated.');

                return Command::SUCCESS;
            }

            $result = $this->maintenance->setup();
        } catch (SearchIndexError|SearchUnavailable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->lock->release();
        }

        if (null !== $result->outdatedIndex) {
            $io->warning(\sprintf(
                'The index "%s" was built from another index definition or document version, or has another number of shards, and is left as it is. Search results are wrong until you run catalog:reindex to rebuild it with the current one.',
                $result->outdatedIndex,
            ));
        }
        if ([] !== $result->orphans) {
            $io->warning(\sprintf(
                "Indexes the alias does not point to (left in place; delete them when no longer needed):\n%s",
                implode("\n", $result->orphans),
            ));
        }
        $io->success('The search index is set up.');

        return Command::SUCCESS;
    }

    /**
     * The lock is refused. With an active run of the asynchronous rebuild, the index of that run decides: one of the
     * definition and document version of this code (a compatible deployment) leaves the run alone and, with the alias on
     * exactly one index, there is nothing to set up, so the Job migrate goes on; the checks of the definition of the
     * active index wait for the next setup. An index of another definition or document version, or one that is gone, is
     * a refusal: Argo CD then starts no pod of this version, and the run goes on with the version that started it.
     *
     * Without an active run the holder is a rebuild that is starting (before its run is saved, perhaps before its index and
     * the rebuild alias exist), a synchronous rebuild, another setup or the creation of a product: nothing confirms which
     * index a rebuild will write, so it is a refusal too, as with --recreate, without the alias or with it on other than
     * one index; the Job retries its pod.
     */
    private function whileARebuildRuns(SymfonyStyle $io, bool $recreate): int
    {
        $refusal = 'A rebuild or setup of the search index is running. Try again when it has finished.';
        if ($recreate) {
            $io->error($refusal);

            return Command::FAILURE;
        }
        try {
            $run = $this->runs->active(AsyncProductSearchIndexRebuild::DOCUMENT_TYPE);
            if (null === $run) {
                $io->error($refusal);

                return Command::FAILURE;
            }
            if (!$this->maintenance->isCurrent($run->targetIndex)) {
                $io->error(\sprintf(
                    'The rebuild run %s writes the index "%s", which this version cannot confirm (another index definition or document version, or no longer there): this deployment is incompatible with the rebuild and is refused, nothing changed. Let the run end (catalog:reindex) or abort it (catalog:reindex:abort), then run this Job again.',
                    $run->id,
                    $run->targetIndex,
                ));

                return Command::FAILURE;
            }
            $index = $this->maintenance->activeIndex();
        } catch (SearchIndexError|SearchUnavailable) {
            $io->error($refusal);

            return Command::FAILURE;
        }
        $io->success(\sprintf(
            'The rebuild run %s writes the index "%s" of this version; the alias is on the index "%s", so there is nothing to set up now. The checks of the index definition wait for the next setup.',
            $run->id,
            $run->targetIndex,
            $index,
        ));

        return Command::SUCCESS;
    }
}
