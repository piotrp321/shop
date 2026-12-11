<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\View\BackofficeReviewView;

/**
 * A page of the export of the list of the reviews: its reviews as rows of the list (with the names of their products),
 * the cursor after them (the cursor it was read after when it is empty) and whether the reviews ended.
 */
final readonly class ReviewExportPage
{
    /**
     * @param list<BackofficeReviewView> $items
     * @param array<string, mixed>       $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
