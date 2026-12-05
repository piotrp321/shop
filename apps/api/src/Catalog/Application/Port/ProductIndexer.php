<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Search\IndexOutcome;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;

/**
 * Writes single documents through the alias and, while a rebuild runs, to its new index too.
 */
interface ProductIndexer
{
    /**
     * Writes the document unless the index already holds a newer version (then the outcome is Stale).
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function index(ProductDocument $document): IndexOutcome;

    /**
     * Writes the documents in one request, each like index(); the failure of any document fails the call after all
     * were sent, permanently (SearchIndexError) when any failure is permanent.
     *
     * @param list<ProductDocument> $documents
     *
     * @return list<IndexOutcome> in the order of the documents
     *
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function indexMany(array $documents): array;

    /**
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function countDocuments(): int;
}
