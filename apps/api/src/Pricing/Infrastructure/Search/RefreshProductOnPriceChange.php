<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Search;

use App\Catalog\Application\Query\GetProductPageKeys;
use App\Catalog\Application\Query\GetVariants;
use App\Catalog\Application\Query\ProductPageKeys;
use App\Catalog\Application\Query\VariantInfo;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\VariantPriceChanged;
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
 * A changed price changes the prices and the "from" price of the product in the search index and makes its cached
 * pages stale. The events come in batches (BoundedWaitBatch: up to 100, the first waiting at most a second): the
 * variants of a batch come from Catalog with one query (GetVariants on query.bus), every product is written to the
 * index once with one bulk request (ProductIndexing::reindexEach), then every product is purged in Varnish and
 * revalidated in the store once, with its tags in parts of 100. Idempotent: the index keeps the document of the newest
 * read, and a purge and a revalidation only refresh the pages from the current data.
 *
 * The pages do not come from the index, so a failure of the index does not keep them stale: they are invalidated
 * even when the write fails. A transient failure then fails every event of the batch, which are retried; a permanent failure of a product
 * fails only the events of that product, which go to `failed`. A failed invalidation fails the whole batch and is
 * retried with the write, which the version of the document makes harmless.
 *
 * A change from the demo seed is acked without any work: `make seed` rebuilds the index after all the seeds and ends
 * with storefront:cache:purge-all. So is a tax reconciliation: it keeps the gross price and the history, the index
 * holds neither the rate nor the net, and the pages show the gross price.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final class RefreshProductOnPriceChange implements BatchHandlerInterface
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
    public function __invoke(VariantPriceChanged $event, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($event, $ack);
    }

    /**
     * @param list<array{VariantPriceChanged, Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        $pending = [];
        foreach ($jobs as [$event, $ack]) {
            if (PriceChangeSource::Seed === $event->source || PriceChangeSource::TaxReconciliation === $event->source) {
                $ack->ack();
            } else {
                $pending[] = [strtolower($event->variantId), $ack];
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
        $failures = [];
        $transient = null;
        if ([] !== $productIds) {
            try {
                // ProductNotFound and Stale are handled too: there is nothing (newer) to write.
                $failures = $this->indexing->reindexEach($productIds);
            } catch (SearchUnavailable|OfferFactsUnavailable $e) {
                $transient = $e;
            }
            $this->invalidatePages($productIds);
        }
        if (null !== $transient) {
            throw $transient;
        }

        foreach ($pending as [$variantId, $ack]) {
            $failure = $failures[$variants[$variantId]->productId ?? ''] ?? null;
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
