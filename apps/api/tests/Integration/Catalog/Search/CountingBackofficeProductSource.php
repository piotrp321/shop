<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use App\Shared\Domain\BoundedCount;

/**
 * Passes every call to the source it wraps and counts the page and count calls, so a test can tell the database was not asked.
 */
final class CountingBackofficeProductSource implements BackofficeProductSource
{
    /** @var array{page: int, count: int} */
    public array $calls = ['page' => 0, 'count' => 0];

    public function __construct(private readonly BackofficeProductSource $inner)
    {
    }

    public function page(?string $term, ?CategoryPath $category, ?ProductStatus $status, ?ProductCursor $after, ProductSort $sort, int $limit, bool $withoutImages = false): array
    {
        ++$this->calls['page'];

        return $this->inner->page($term, $category, $status, $after, $sort, $limit, $withoutImages);
    }

    public function count(?string $term, ?CategoryPath $category, ?ProductStatus $status, bool $withoutImages = false, int $limit = 10_000): BoundedCount
    {
        ++$this->calls['count'];

        return $this->inner->count($term, $category, $status, $withoutImages, $limit);
    }

    public function summaries(array $ids): array
    {
        return $this->inner->summaries($ids);
    }
}
