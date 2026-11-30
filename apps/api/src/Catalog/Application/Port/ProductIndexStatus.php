<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;

/**
 * What the search index holds of one product, as the list of the panel sees it (docs/features/admin-queries/spec.md, D12).
 */
interface ProductIndexStatus
{
    /**
     * The version of the product (`catalog_product.version`) of its document, as a search sees it: a write that the index
     * has not refreshed yet is not seen. Null when the search sees no document of the product, or one without a version.
     *
     * @param string $productId a UUID in lower case
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function indexedVersion(string $productId): ?int;
}
