<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Domain\ReviewStatus;

/**
 * A page of the reviews for the panel, of one status or of all, the latest written first.
 */
final readonly class ListBackofficeReviews
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    /**
     * @param string|null $productId only the reviews of this product (a UUID in lower case)
     */
    public function __construct(public ?ReviewStatus $status, public ?string $cursor = null, public int $perPage = self::DEFAULT_PER_PAGE, public ?string $productId = null)
    {
    }
}
