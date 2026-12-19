<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Command\SettleCategoryReindexBatch;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Shared\Infrastructure\Indexing\DocumentIndexer;
use App\Shared\Infrastructure\Indexing\IndexDocuments;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A batch of the run of a category subtree (docs/features/async-indexing/spec.md, "Reindeks kategorii"; a price refresh
 * after a category promotion started or ended, docs/features/promotions/spec.md, R9): the products are reindexed on the
 * live index (external_gte: a newer document stays), and then
 * - a price refresh invalidates their pages, so the listings show the new prices only once the index has them;
 * - a reindexing after a rename or a move leaves the pages to the invalidation of the catalog that completes the run,
 *   so it does not purge the pages of every product of the subtree;
 * - the run counts the batch ({@see SettleCategoryReindexBatch}), outside this write: no transaction spans the index.
 * A run the database no longer has (the demo seed empties the table) only invalidates the pages.
 *
 * A transient failure of the index, of the offers or of Varnish is retried by the transport; a permanent failure of the
 * index goes to `failed` at once.
 */
final readonly class ProductRefreshIndexer implements DocumentIndexer
{
    public const string TYPE = 'product-refresh';
    public const int MAX_IDS = 500;

    public function __construct(
        private ProductIndexing $indexing,
        private StorefrontCatalogCache $storefront,
        private CategoryReindexRuns $runs,
        #[Autowire(service: 'command.bus')]
        private MessageBusInterface $commandBus,
    ) {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function index(IndexDocuments $message): void
    {
        if ([] === $message->ids || \count($message->ids) > self::MAX_IDS || $message->batch < 0) {
            throw new UnrecoverableMessageHandlingException(\sprintf('A batch of a subtree has 1 to %d ids and a number from 0.', self::MAX_IDS));
        }

        try {
            $run = $this->runs->find($message->runId);
            $this->indexing->reindexMany($message->ids);
            if (null === $run || $run->priceRefresh) {
                $this->storefront->invalidateProducts($message->ids);
            }
        } catch (\InvalidArgumentException|SearchIndexError $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }

        if (null !== $run) {
            $this->commandBus->dispatch(new SettleCategoryReindexBatch($message->runId, $message->batch));
        }
    }
}
