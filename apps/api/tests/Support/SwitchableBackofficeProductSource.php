<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalBackofficeProductSource;
use App\Shared\Domain\BoundedCount;

/**
 * The BackofficeProductSource port in the test environment: the database until a test calls use(). The functional tests of
 * the lists of the panel create their products in PostgreSQL only (nothing indexes them), so they read them from there; a
 * test of the index, of its failure or of the fallback points the application at the real source (index first, database
 * after it) or at a stub. Needs a client with disableReboot().
 */
final class SwitchableBackofficeProductSource implements BackofficeProductSource
{
    private ?BackofficeProductSource $replacement = null;

    public function __construct(private readonly DbalBackofficeProductSource $default)
    {
    }

    public function use(BackofficeProductSource $replacement): void
    {
        $this->replacement = $replacement;
    }

    public function page(?string $term, ?CategoryPath $category, ?ProductStatus $status, ?ProductCursor $after, ProductSort $sort, int $limit, bool $withoutImages = false): array
    {
        return $this->source()->page($term, $category, $status, $after, $sort, $limit, $withoutImages);
    }

    public function count(?string $term, ?CategoryPath $category, ?ProductStatus $status, bool $withoutImages = false, int $limit = 10_000): BoundedCount
    {
        return $this->source()->count($term, $category, $status, $withoutImages, $limit);
    }

    public function summaries(array $ids): array
    {
        return $this->source()->summaries($ids);
    }

    private function source(): BackofficeProductSource
    {
        return $this->replacement ?? $this->default;
    }
}
