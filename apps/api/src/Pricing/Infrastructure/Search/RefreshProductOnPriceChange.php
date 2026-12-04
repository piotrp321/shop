<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Search;

use App\Catalog\Application\Query\GetVariant;
use App\Catalog\Application\Query\VariantInfo;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\VariantPriceChanged;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A changed price changes the prices and the "from" price of the product in the search index and makes its cached
 * pages stale. One handler for both, so the product comes from Catalog once (GetVariant on query.bus): Catalog's
 * ProductIndexing writes the product again from its current state, then the product is purged in Varnish and
 * revalidated in the store. Idempotent: the index keeps the document of the newest read, and a purge and a
 * revalidation only refresh the pages from the current data.
 *
 * The pages do not come from the index, so a failure of the index does not keep them stale: they are invalidated, then
 * the failure is thrown (a transient one is retried, which writes and invalidates again; a permanent one goes to
 * `failed`). A failed invalidation is retried with the write, which the version of the document makes harmless.
 *
 * A change from the demo seed is acked without any work: `make seed` rebuilds the index after all the seeds and ends
 * with storefront:cache:purge-all. So is a tax reconciliation: it keeps the gross price and the history, the index
 * holds neither the rate nor the net, and the pages show the gross price.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final class RefreshProductOnPriceChange
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly ProductIndexing $indexing,
        private readonly StorefrontCache $cache,
    ) {
        $this->messageBus = $queryBus;
    }

    /**
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure of the index; Messenger retries the message
     * @throws UnrecoverableMessageHandlingException   a permanent failure of the index; the message goes to `failed`
     * @throws StorefrontCacheFailure                  Varnish or the store failed; Messenger retries the message
     */
    public function __invoke(VariantPriceChanged $event): void
    {
        if (PriceChangeSource::Seed === $event->source || PriceChangeSource::TaxReconciliation === $event->source) {
            return;
        }
        $variant = $this->handle(new GetVariant($event->variantId));
        \assert(null === $variant || $variant instanceof VariantInfo);
        // A variant Catalog does not know has no product to reindex and no page to refresh.
        if (null === $variant) {
            return;
        }

        $failure = null;
        try {
            // ProductNotFound and Stale are handled too: there is nothing (newer) to write.
            $this->indexing->reindex($variant->productId);
        } catch (SearchIndexError $e) {
            $failure = new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        } catch (SearchUnavailable|OfferFactsUnavailable $e) {
            $failure = $e;
        }
        $this->cache->invalidateProduct($variant->productId);
        if (null !== $failure) {
            throw $failure;
        }
    }
}
