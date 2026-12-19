<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Search;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionPricesChanged;
use App\Shared\Infrastructure\Messaging\BoundedWaitBatch;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;

/**
 * A promotion that starts, ends or moves its end changes the prices and the "from" price of its products in the search
 * index: Catalog's ProductIndexing writes the products again from their current state, with the effective prices read
 * now. The event carries the product, so Catalog is not asked for it. A promotion of up to 1000 variants publishes one
 * event per product, so the events come in batches (BoundedWaitBatch: up to 100, the first waiting at most a second),
 * as for a changed price: every product of a batch is written to the index once with one bulk request
 * (ProductIndexing::reindexEach), then the pages of every product and the listings of their categories are dropped in
 * the cache of the store once (StorefrontCatalogCache::invalidateProducts()). Idempotent: the index keeps the document
 * of the newest read, and a purge only drops what is cached.
 *
 * The pages do not come from the index, so they are invalidated also when the write fails. A transient failure then
 * fails every event of the batch, which are retried; a permanent failure of a product fails only the events of that
 * product, which go to `failed`. A failed invalidation fails the whole batch and is retried with the write, which the
 * version of the document makes harmless. An event that does not name its product by a UUID goes to `failed` alone.
 *
 * A change from the demo seed is acked without reindexing: `make seed` rebuilds the index after all the seeds.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final class ReindexProductOnPromotionChange implements BatchHandlerInterface
{
    use BoundedWaitBatch;

    // The format ProductIndexing and the cache of the store accept (any version, case-insensitive): one malformed id
    // would otherwise fail the read of the whole batch.
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    public function __construct(private readonly ProductIndexing $indexing, private readonly StorefrontCatalogCache $storefront)
    {
    }

    /**
     * @return mixed the number of events waiting in the batch; without an acknowledger the event is handled at once
     *
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure (handled at once only)
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index or no UUID (handled at once only)
     * @throws \RuntimeException                       the cache of the store failed (handled at once only)
     */
    public function __invoke(PromotionPricesChanged $event, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($event, $ack);
    }

    /**
     * @param list<array{PromotionPricesChanged, Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        $pending = [];
        foreach ($jobs as [$event, $ack]) {
            if (PromotionPriceChangeSource::Seed === $event->source) {
                $ack->ack();
            } elseif (1 !== preg_match(self::UUID, $event->productId)) {
                $ack->nack(new UnrecoverableMessageHandlingException('PromotionPricesChanged does not name its product by its UUID.'));
            } else {
                $pending[] = [strtolower($event->productId), $ack];
            }
        }
        if ([] === $pending) {
            return;
        }

        $productIds = array_values(array_unique(array_column($pending, 0)));
        $failures = [];
        $transient = null;
        try {
            // ProductNotFound and Stale are handled too: there is nothing (newer) to write.
            $failures = $this->indexing->reindexEach($productIds);
        } catch (SearchUnavailable|OfferFactsUnavailable $e) {
            $transient = $e;
        }
        // The product pages do not come from the index: a failed write must not keep their old prices.
        $this->storefront->invalidateProducts($productIds);
        if (null !== $transient) {
            throw $transient;
        }

        foreach ($pending as [$productId, $ack]) {
            $failure = $failures[$productId] ?? null;
            if (null === $failure) {
                $ack->ack();
            } else {
                $ack->nack(new UnrecoverableMessageHandlingException($failure->getMessage(), previous: $failure));
            }
        }
    }
}
