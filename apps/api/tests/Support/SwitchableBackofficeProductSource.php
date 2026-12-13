<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalBackofficeProductSource;
use App\Catalog\Infrastructure\Search\IndexFirstBackofficeProductSource;
use App\Shared\Domain\BoundedCount;

/**
 * The BackofficeProductSource port in the test environment: the database until a test calls use(). The functional tests of
 * the lists of the panel create their products in PostgreSQL only (nothing indexes them), so they read them from there; a
 * test of the index, of its failure or of the fallback points the application at the real source (index first, database
 * after it) or at a stub. A filter of the offer or the sort by price, which only the index answers, reads the index first (empty
 * unless the test indexed something). Needs a client with disableReboot().
 */
final class SwitchableBackofficeProductSource implements BackofficeProductSource
{
    private ?BackofficeProductSource $replacement = null;

    public function __construct(private readonly DbalBackofficeProductSource $default, private readonly IndexFirstBackofficeProductSource $index)
    {
    }

    public function use(BackofficeProductSource $replacement): void
    {
        $this->replacement = $replacement;
    }

    public function page(?string $term, ?CategoryPath $category, ?ProductStatus $status, ?ProductCursor $after, ProductSort $sort, int $limit, bool $withoutImages = false, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): array
    {
        return $this->source($offer, $sort)->page($term, $category, $status, $after, $sort, $limit, $withoutImages, $offer);
    }

    public function count(?string $term, ?CategoryPath $category, ?ProductStatus $status, bool $withoutImages = false, int $limit = 10_000, BackofficeOfferFilter $offer = new BackofficeOfferFilter()): BoundedCount
    {
        return $this->source($offer)->count($term, $category, $status, $withoutImages, $limit, $offer);
    }

    public function summaries(array $ids): array
    {
        return $this->source()->summaries($ids);
    }

    private function source(BackofficeOfferFilter $offer = new BackofficeOfferFilter(), ?ProductSort $sort = null): BackofficeProductSource
    {
        if (null !== $this->replacement) {
            return $this->replacement;
        }

        return $offer->isEmpty() && true !== $sort?->byPrice() ? $this->default : $this->index;
    }
}
