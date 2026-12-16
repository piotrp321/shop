<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\CatalogSnapshots;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportPricesHandler
{
    public function __construct(
        private CatalogSnapshots $snapshots,
        private PriceListItems $items,
    ) {
    }

    public function __invoke(ExportPrices $query): PriceExportPage
    {
        $page = $this->snapshots->read($query->term, $query->categoryId, $query->status, $query->withoutImages, $query->cursor, $query->limit, $query->purchasable, $query->priceMin, $query->priceMax, $query->brands);

        return new PriceExportPage($this->items->of($page->products), $page->cursor, $page->ended);
    }
}
