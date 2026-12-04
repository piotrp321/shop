<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Search;

use App\Catalog\Application\Query\GetVariant;
use App\Catalog\Application\Query\VariantInfo;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockLevelChanged;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A changed availability level makes the cached pages of the product stale (they show the level), and a variant that
 * can be bought now and could not before, or the other way round, changes the "from" price and the facets of the
 * product in the search index; the document holds only whether a variant can be bought, so a change between in and low
 * stock writes nothing to it. One handler for both, so the product comes from Catalog once (GetVariant on query.bus):
 * Catalog's ProductIndexing writes the product again from its current state when needed, then the product is purged
 * in Varnish and revalidated in the store. Idempotent: the index keeps the document of the newest read, and a purge and
 * a revalidation only refresh the pages from the current data.
 *
 * The pages do not come from the index, so a failure of the index does not keep them stale: they are invalidated, then
 * the failure is thrown (a transient one is retried, which writes and invalidates again; a permanent one goes to
 * `failed`). A failed invalidation is retried with the write, which the version of the document makes harmless.
 *
 * A change from the demo seed is acked without any work: `make seed` rebuilds the index after all the seeds and ends
 * with storefront:cache:purge-all, and an invalidation per seeded stock would hold up the queue of the worker.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final class RefreshProductOnStockLevelChange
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
    public function __invoke(StockLevelChanged $event): void
    {
        if (StockChangeSource::Seed === $event->source) {
            return;
        }
        $variant = $this->handle(new GetVariant($event->variantId));
        \assert(null === $variant || $variant instanceof VariantInfo);
        // A variant Catalog does not know has no product to reindex and no page to refresh.
        if (null === $variant) {
            return;
        }

        $failure = null;
        if ($event->changesWhetherItCanBeBought()) {
            try {
                // ProductNotFound and Stale are handled too: there is nothing (newer) to write.
                $this->indexing->reindex($variant->productId);
            } catch (SearchIndexError $e) {
                $failure = new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
            } catch (SearchUnavailable|OfferFactsUnavailable $e) {
                $failure = $e;
            }
        }
        $this->cache->invalidateProduct($variant->productId);
        if (null !== $failure) {
            throw $failure;
        }
    }
}
