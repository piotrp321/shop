<?php

declare(strict_types=1);

namespace App\Catalog\UI\Console;

use App\Catalog\Application\Port\SearchIndexMaintenance;
use App\Catalog\Application\Port\SearchIndexRebuildLock;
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
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Delete the alias and all its indexes, then create them again (refused in prod)')]
        bool $recreate = false,
    ): int {
        if ($recreate && 'prod' === $this->environment) {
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
                'The index "%s" was built from another index definition or document version, or has more than one shard, and is left as it is. Search results are wrong until you run catalog:reindex to rebuild it with the current one.',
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
     * The lock is held by a rebuild, another setup or the creation of a product; which one is not known here, so the
     * message names them all. With the alias on exactly one index there is nothing to set up, so the
     * Job migrate of a deployment goes on and the rebuild is left alone; the checks of the definition wait for the next setup.
     * Without the alias, with the alias on other than one index, or with --recreate it is a refusal, as before.
     */
    private function whileARebuildRuns(SymfonyStyle $io, bool $recreate): int
    {
        $refusal = 'A rebuild or setup of the search index is running. Try again when it has finished.';
        if ($recreate) {
            $io->error($refusal);

            return Command::FAILURE;
        }
        try {
            $index = $this->maintenance->activeIndex();
        } catch (SearchIndexError|SearchUnavailable) {
            $io->error($refusal);

            return Command::FAILURE;
        }
        $io->success(\sprintf(
            'Another operation on the search index (a rebuild, a setup or the creation of a product) holds its lock; the alias is on the index "%s", so there is nothing to set up now. The checks of the index definition wait for the next setup.',
            $index,
        ));

        return Command::SUCCESS;
    }
}
