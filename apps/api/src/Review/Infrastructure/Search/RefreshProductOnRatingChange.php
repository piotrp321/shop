<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Search;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Review\Domain\ProductRatingChanged;
use App\Shared\Infrastructure\Messaging\BoundedWaitBatch;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;

/**
 * Changed published ratings change the stars of the product tile in the search index and make the cached pages of the
 * product (its page, its reviews, the listings of its categories in the next window) stale (D7). The events come in
 * batches (BoundedWaitBatch: up to 100, the first waiting at most a second), as for a changed price: every product of
 * a batch is written to the index once with one bulk request (ProductIndexing::reindexEach), then its pages are dropped
 * once (StorefrontCatalogCache::invalidateProducts()). ProductIndexing reads the current ratings, and the index keeps
 * the document of the newest read, so a repeated or reordered event is harmless; a product the catalog no longer has
 * is passed over.
 *
 * The page and the reviews do not come from the index, so they are invalidated also when the write fails. A transient
 * failure fails every event of the batch, which are retried; a permanent failure of a product fails only the events of
 * that product, which go to `failed`; so does an event that does not name its product by a UUID, alone.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final class RefreshProductOnRatingChange implements BatchHandlerInterface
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
    public function __invoke(ProductRatingChanged $event, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($event, $ack);
    }

    /**
     * @param list<array{ProductRatingChanged, Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        $pending = [];
        foreach ($jobs as [$event, $ack]) {
            if (1 === preg_match(self::UUID, $event->productId)) {
                $pending[] = [strtolower($event->productId), $ack];
            } else {
                $ack->nack(new UnrecoverableMessageHandlingException('ProductRatingChanged does not name its product by its UUID.'));
            }
        }
        if ([] === $pending) {
            return;
        }

        $productIds = array_values(array_unique(array_column($pending, 0)));
        $failures = [];
        $transient = null;
        try {
            $failures = $this->indexing->reindexEach($productIds);
        } catch (SearchUnavailable|OfferFactsUnavailable $e) {
            $transient = $e;
        }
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
