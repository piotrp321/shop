<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Storefront;

use App\Catalog\Application\Query\GetProductPageKeys;
use App\Catalog\Application\Query\ProductPageKeys;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionPricesChanged;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\ListingPurges;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A promotion that starts, ends or moves its end makes the cached pages of its product stale: purges the product in
 * Varnish (with the HTML of its page), then revalidates it in the store; the listings of its categories go to the next
 * window of ListingPurges. The slug and the categories come from Catalog (GetProductPageKeys).
 * Idempotent: a purge and a revalidation of a tag only refresh it from the current data, however often they run.
 *
 * A change from the demo seed is acked without any request: `make seed` ends with storefront:cache:purge-all.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class InvalidateStorefrontOnPromotionChange
{
    public function __construct(
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
        private StorefrontCache $cache,
        private ListingPurges $listings,
    ) {
    }

    /**
     * @throws StorefrontCacheFailure Varnish or the store failed; Messenger retries the message
     */
    public function __invoke(PromotionPricesChanged $event): void
    {
        if (PromotionPriceChangeSource::Seed === $event->source) {
            return;
        }

        $productId = strtolower($event->productId);
        $keys = $this->queryBus->dispatch(new GetProductPageKeys([$productId]))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($keys));
        $key = $keys[$productId] ?? null;
        $tags = [CacheTags::product($productId)];
        if ($key instanceof ProductPageKeys) {
            $tags[] = CacheTags::productSlug($key->slug);
        }
        $this->cache->invalidateTags($tags);
        $this->listings->add($key instanceof ProductPageKeys ? $key->categoryIds : []);
    }
}
