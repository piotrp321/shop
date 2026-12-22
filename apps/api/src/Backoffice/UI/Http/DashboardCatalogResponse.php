<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\CatalogSection;

final readonly class DashboardCatalogResponse
{
    public function __construct(
        public ?DashboardProductCountResponse $productCount,
        public int $categoryCount,
    ) {
    }

    public static function of(CatalogSection $catalog): self
    {
        return new self(
            null === $catalog->estimatedProductCount ? null : new DashboardProductCountResponse($catalog->estimatedProductCount),
            $catalog->categoryCount,
        );
    }
}
