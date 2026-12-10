<?php

declare(strict_types=1);

namespace App\Catalog\Application\EventHandler;

use App\Catalog\Application\Event\ProductChanged;
use App\Catalog\Application\Event\ProductCreated;
use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\OfferFactsUnavailable;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Writes a created or changed (edited, published, unpublished) product to the search index, a draft as a draft
 * document. The handler uses only the id of the event; ProductIndexing reads the current state, and the index rejects
 * the write of an older read. A repeated or reordered event therefore ends here without a retry.
 *
 * Once the document is in the index, a changed product drops its pages in the cache of the store, and the listings of
 * its categories and of those it left go to the next window of the grouped purges (docs/features/frontend-cache/spec.md,
 * F8, F9); also when the write was stale, since the categories it left are not in the newer event, and when the write
 * failed, since the pages do not come from the index (the retry purges again after the write). A created product is a
 * draft: no page shows it.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class IndexProduct
{
    public function __construct(private ProductIndexing $indexing, private StorefrontCatalogCache $storefront)
    {
    }

    /**
     * @throws SearchUnavailable|OfferFactsUnavailable a transient failure; Messenger retries the message
     * @throws UnrecoverableMessageHandlingException   a permanent failure or a product that does not exist; the message goes to `failed`
     * @throws \RuntimeException                       the cache of the store did not take the invalidation; Messenger retries the message
     */
    public function __invoke(ProductCreated|ProductChanged $event): void
    {
        try {
            // Stale is a handled message too: the index already holds the document of a newer read.
            $outcome = $this->indexing->reindex($event->productId);
        } catch (SearchIndexError|SearchUnavailable|OfferFactsUnavailable $e) {
            // The product page does not come from the index: a failed write must not keep it stale while it is retried.
            $this->invalidate($event);
            if ($e instanceof SearchIndexError) {
                throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
            }
            throw $e;
        }

        if (ReindexOutcome::ProductNotFound === $outcome) {
            // The catalog has no deletion, so a created or changed product that cannot be read is an inconsistency to
            // look at, not something a retry fixes.
            throw new UnrecoverableMessageHandlingException(\sprintf('Product "%s" from %s does not exist.', $event->productId, $event::class));
        }
        $this->invalidate($event);
    }

    /**
     * @throws UnrecoverableMessageHandlingException the event does not name the product and its categories by UUIDs
     * @throws \RuntimeException                     the cache of the store did not take the invalidation
     */
    private function invalidate(ProductCreated|ProductChanged $event): void
    {
        if (!$event instanceof ProductChanged) {
            return;
        }
        try {
            $this->storefront->invalidateProducts([$event->productId], $event->leftCategoryIds);
        } catch (\InvalidArgumentException $e) {
            // Catalog publishes only what it accepted, so a retry cannot fix this.
            throw new UnrecoverableMessageHandlingException('ProductChanged does not name its product and categories by UUIDs.', previous: $e);
        }
    }
}
