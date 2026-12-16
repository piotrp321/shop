<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Search;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Review\Domain\ProductRatingChanged;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Changed published ratings change the stars of the product tile in the search index and make the cached pages of the
 * product (its page, its reviews, the listings of its categories in the next window) stale (D7). ProductIndexing reads
 * the current ratings, and the index keeps the document of the newest read, so a repeated or reordered event is
 * harmless; a product the catalog no longer has is passed over.
 *
 * The page and the reviews do not come from the index, so they are invalidated also when the write fails; a transient
 * failure is retried, a permanent one goes to `failed`.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class RefreshProductOnRatingChange
{
    public function __construct(private ProductIndexing $indexing, private StorefrontCatalogCache $storefront)
    {
    }

    /**
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure; Messenger retries the message
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index
     * @throws \RuntimeException                       the cache of the store did not take the invalidation
     */
    public function __invoke(ProductRatingChanged $event): void
    {
        try {
            $failures = $this->indexing->reindexEach([$event->productId]);
        } finally {
            $this->storefront->invalidateProducts([$event->productId]);
        }
        foreach ($failures as $failure) {
            throw new UnrecoverableMessageHandlingException($failure->getMessage(), previous: $failure);
        }
    }
}
