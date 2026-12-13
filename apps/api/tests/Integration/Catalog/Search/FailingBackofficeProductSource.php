<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use App\Shared\Domain\BoundedCount;

/**
 * A database that fails every page and count with the given exception, and records the attempts.
 */
final class FailingBackofficeProductSource implements BackofficeProductSource
{
    /** @var list<string> */
    public array $attempts = [];

    public function __construct(private readonly \Throwable $failure)
    {
    }

    public function page(?string $term, ?CategoryPath $category, ?ProductStatus $status, ?ProductCursor $after, ProductSort $sort, int $limit, bool $withoutImages = false, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): array
    {
        $this->attempts[] = 'page';

        throw $this->failure;
    }

    public function count(?string $term, ?CategoryPath $category, ?ProductStatus $status, bool $withoutImages = false, int $limit = 10_000, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): BoundedCount
    {
        $this->attempts[] = 'count';

        throw $this->failure;
    }

    public function summaries(array $ids): array
    {
        throw $this->failure;
    }
}
