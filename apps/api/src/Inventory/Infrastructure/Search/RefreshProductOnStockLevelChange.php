<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Search;

use App\Catalog\Application\Query\GetProductPageKeys;
use App\Catalog\Application\Query\GetVariants;
use App\Catalog\Application\Query\ProductPageKeys;
use App\Catalog\Application\Query\VariantInfo;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockLevelChanged;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\ListingPurges;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Shared\Infrastructure\Messaging\BoundedWaitBatch;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A changed availability level makes the cached pages of the product stale (they show the level), and a variant that
 * can be bought now and could not before, or the other way round, changes the "from" price and the facets of the
 * product in the search index; the document holds only whether a variant can be bought, so a change between in and low
 * stock writes nothing to it. The events come in batches (BoundedWaitBatch: up to 100, the first waiting at most a
 * second): the variants of a batch come from Catalog with one query (GetVariants on query.bus), every product that
 * needs it is written to the index once with one bulk request (ProductIndexing::reindexEach), then every product is
 * purged in Varnish and revalidated in the store once, with its tags in parts of 100. Idempotent: the index keeps the
 * document of the newest read, and a purge and a revalidation only refresh the pages from the current data.
 *
 * The pages do not come from the index, so a failure of the index does not keep them stale: they are invalidated
 * even when the write fails. A transient failure then fails every event of the batch, which are retried; a permanent failure of a product
 * fails only the events of that product, which go to `failed`. A failed invalidation fails the whole batch and is
 * retried with the write, which the version of the document makes harmless.
 *
 * A change from the demo seed is acked without any work: `make seed` rebuilds the index after all the seeds and ends
 * with storefront:cache:purge-all, and an invalidation per seeded stock would hold up the queue of the worker.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final class RefreshProductOnStockLevelChange implements BatchHandlerInterface
{
    use BoundedWaitBatch;

    public function __construct(
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
        private readonly ProductIndexing $indexing,
        private readonly StorefrontCache $cache,
        private readonly ListingPurges $listings,
    ) {
    }

    /**
     * @return mixed the number of events waiting in the batch; without an acknowledger the event is handled at once
     *
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure of the index (handled at once only)
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index (handled at once only)
     * @throws StorefrontCacheFailure                  Varnish or the store failed (handled at once only)
     */
    public function __invoke(StockLevelChanged $event, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($event, $ack);
    }

    /**
     * @param list<array{StockLevelChanged, Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        $pending = [];
        $reindexed = [];
        foreach ($jobs as [$event, $ack]) {
            if (StockChangeSource::Seed === $event->source) {
                $ack->ack();
                continue;
            }
            $variantId = strtolower($event->variantId);
            $pending[] = [$variantId, $ack];
            if ($event->changesWhetherItCanBeBought()) {
                $reindexed[$variantId] = true;
            }
        }
        if ([] === $pending) {
            return;
        }

        $variants = $this->queryBus->dispatch(new GetVariants(array_values(array_unique(array_column($pending, 0)))))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($variants));
        /** @var array<string, VariantInfo> $variants */
        // A variant Catalog does not know has no product to reindex and no page to refresh.
        $productIds = array_values(array_unique(array_map(static fn (VariantInfo $variant): string => $variant->productId, $variants)));
        $toReindex = array_values(array_unique(array_map(
            static fn (VariantInfo $variant): string => $variant->productId,
            array_values(array_intersect_key($variants, $reindexed)),
        )));
        $failures = [];
        $transient = null;
        if ([] !== $toReindex) {
            try {
                // ProductNotFound and Stale are handled too: there is nothing (newer) to write.
                $failures = $this->indexing->reindexEach($toReindex);
            } catch (SearchUnavailable|OfferFactsUnavailable $e) {
                $transient = $e;
            }
        }
        if ([] !== $productIds) {
            $this->invalidatePages($productIds);
        }
        if (null !== $transient) {
            throw $transient;
        }

        foreach ($pending as [$variantId, $ack]) {
            // An event that wrote nothing to the index needed only the invalidation, which ran.
            $failure = isset($reindexed[$variantId]) ? $failures[$variants[$variantId]->productId ?? ''] ?? null : null;
            if (null === $failure) {
                $ack->ack();
            } else {
                $ack->nack(new UnrecoverableMessageHandlingException($failure->getMessage(), previous: $failure));
            }
        }
    }

    /**
     * The tags of the products and of their pages, purged and revalidated now; the listings of their categories in
     * the next window of ListingPurges (docs/features/frontend-cache/spec.md, F6, F7).
     *
     * @param list<string> $productIds
     */
    private function invalidatePages(array $productIds): void
    {
        $keys = $this->queryBus->dispatch(new GetProductPageKeys($productIds))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($keys));
        /** @var array<string, ProductPageKeys> $keys */
        $tags = [];
        $categoryIds = [];
        foreach ($productIds as $productId) {
            $tags[] = CacheTags::product($productId);
            $key = $keys[strtolower($productId)] ?? null;
            if (null !== $key) {
                $tags[] = CacheTags::productSlug($key->slug);
                array_push($categoryIds, ...$key->categoryIds);
            }
        }
        $this->cache->invalidateTags($tags);
        $this->listings->add(array_values(array_unique($categoryIds)));
    }
}
