<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Port\StorefrontCatalogCache;

final class SpyStorefrontCatalogCache implements StorefrontCatalogCache
{
    public int $invalidations = 0;
    /** @var list<array{list<string>, list<string>}> the products and the categories they left, per call */
    public array $products = [];
    public \RuntimeException|\InvalidArgumentException|null $failure = null;

    public function invalidateCatalog(): void
    {
        ++$this->invalidations;
        if (null !== $this->failure) {
            throw $this->failure;
        }
    }

    public function invalidateProducts(array $productIds, array $categoryIdsBefore = []): void
    {
        $this->products[] = [$productIds, $categoryIdsBefore];
        if (null !== $this->failure) {
            throw $this->failure;
        }
    }
}
