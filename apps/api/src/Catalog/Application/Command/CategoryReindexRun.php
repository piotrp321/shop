<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * The state of a run of the reindexing of a category subtree ($categoryId) or of the products with a parameter
 * ($parameterKey, the comparison key of its name), exactly one of the two, read under the lock of its row: the last
 * product id of the batches done (null before the first), the number of the batch it expects next, and whether it has
 * finished. The run of a subtree fans its products out to `indexing`, where the workers of the index write them in
 * parallel, and counts the batches: $totalBatches is what the producer sent (null until its last step), $doneBatches
 * what the workers wrote. A price refresh of a subtree (a category promotion started or ended, R9) is such a run too
 * ($priceRefresh).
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
        public ?int $totalBatches = null,
        public int $doneBatches = 0,
    ) {
    }
}
