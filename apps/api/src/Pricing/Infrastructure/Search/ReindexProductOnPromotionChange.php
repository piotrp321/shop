<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Search;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionPricesChanged;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * A promotion that starts, ends or moves its end changes the prices and the "from" price of its product in the search
 * index: Catalog's ProductIndexing writes the product again from its current state, with the effective prices read
 * now. The event carries the product, so Catalog is not asked for it. Idempotent, because the index keeps the
 * document of the newest read. Then the pages of the product and the listings of its categories are dropped in the
 * cache of the store (StorefrontCatalogCache::invalidateProducts()), also when the write failed: the pages do not come
 * from the index.
 *
 * A change from the demo seed is acked without reindexing: `make seed` rebuilds the index after all the seeds.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class ReindexProductOnPromotionChange
{
    public function __construct(private ProductIndexing $indexing, private StorefrontCatalogCache $storefront)
    {
    }

    /**
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure; Messenger retries the message
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index; the message goes to `failed`
     * @throws \RuntimeException                       the cache of the store did not take the invalidation; Messenger retries the message
     */
    public function __invoke(PromotionPricesChanged $event): void
    {
        if (PromotionPriceChangeSource::Seed === $event->source) {
            return;
        }

        try {
            // ProductNotFound and Stale are handled messages too: there is nothing (newer) to write.
            $this->indexing->reindex($event->productId);
        } catch (SearchIndexError|SearchUnavailable|OfferFactsUnavailable $e) {
            // The product page does not come from the index: a failed write must not keep its old price.
            $this->invalidate($event);
            if ($e instanceof SearchIndexError) {
                throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
            }
            throw $e;
        }
        $this->invalidate($event);
    }

    /**
     * @throws UnrecoverableMessageHandlingException the event does not name the product by its UUID
     * @throws \RuntimeException                     the cache of the store did not take the invalidation
     */
    private function invalidate(PromotionPricesChanged $event): void
    {
        try {
            $this->storefront->invalidateProducts([$event->productId]);
        } catch (\InvalidArgumentException $e) {
            throw new UnrecoverableMessageHandlingException('PromotionPricesChanged does not name its product by its UUID.', previous: $e);
        }
    }
}
