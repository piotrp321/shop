<?php

declare(strict_types=1);

namespace App\Review\Application\View;

use App\Shared\Domain\BoundedCount;

final readonly class BackofficeReviewListView
{
    /**
     * @param list<BackofficeReviewView> $items
     * @param BoundedCount|null          $total only on the first page with a next one
     */
    public function __construct(public array $items, public ?string $nextCursor, public ?BoundedCount $total)
    {
    }
}
