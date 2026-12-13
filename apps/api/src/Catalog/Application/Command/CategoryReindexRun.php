<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * The state of a run of the reindexing of a category subtree ($categoryId) or of the products with a parameter
 * ($parameterKey, the comparison key of its name), exactly one of the two, read under the lock of its row: the last product id of
 * the batches done (null before the first), the number of the batch it expects next, and whether it has finished. A
 * price refresh of a subtree (a category promotion started or ended, R9) fans its products out to `indexing` instead
 * of reindexing them in the batch.
 */
final readonly class CategoryReindexRun
{
    public function __construct(
        public string $id,
        public ?string $categoryId,
        public ?string $cursor,
        public int $nextBatch,
        public bool $finished,
        public ?string $parameterKey = null,
        public bool $priceRefresh = false,
    ) {
    }
}
