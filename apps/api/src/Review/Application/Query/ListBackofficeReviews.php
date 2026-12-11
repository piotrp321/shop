<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Domain\ReviewStatus;

/**
 * A page of the reviews for the panel, of one status or of all, the latest written first.
 */
final readonly class ListBackofficeReviews
{
    public const int PER_PAGE = 20;

    public function __construct(public ?ReviewStatus $status, public ?string $cursor = null)
    {
    }
}
