<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\SearchIndexError;
use App\Shared\Infrastructure\Indexing\DocumentIndexer;
use App\Shared\Infrastructure\Indexing\IndexDocuments;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * A batch of a price refresh of a category subtree (docs/features/promotions/spec.md, R9): the products are reindexed
 * on the live index (external_gte: a newer document stays) and then their pages are invalidated, so the listings show
 * the new prices only once the index has them. A transient failure of the index, of the offers or of Varnish is
 * retried by the transport; a permanent failure of the index goes to `failed` at once.
 */
final readonly class ProductRefreshIndexer implements DocumentIndexer
{
    public const string TYPE = 'product-refresh';
    public const int MAX_IDS = 500;

    public function __construct(private ProductIndexing $indexing, private StorefrontCatalogCache $storefront)
    {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function index(IndexDocuments $message): void
    {
        if ([] === $message->ids || \count($message->ids) > self::MAX_IDS) {
            throw new UnrecoverableMessageHandlingException(\sprintf('A batch of a price refresh has 1 to %d ids.', self::MAX_IDS));
        }

        try {
            $this->indexing->reindexMany($message->ids);
            $this->storefront->invalidateProducts($message->ids);
        } catch (\InvalidArgumentException|SearchIndexError $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }
    }
}
