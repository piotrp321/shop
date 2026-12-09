<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\VariantsBySku;
use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Stock\VariantId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetImportStockHandler
{
    public function __construct(
        private VariantsBySku $variants,
        private StockItemRepository $stock,
        private WarehouseDirectory $warehouses,
    ) {
    }

    /**
     * Four reads for all the SKUs: the warehouses, the variants, their stocks and their warehouse rows.
     */
    public function __invoke(GetImportStock $query): ImportStock
    {
        $warehouses = [];
        foreach ($this->warehouses->all() as $warehouse) {
            $warehouses[$warehouse->code] = $warehouse->id;
        }
        $skus = array_values(array_unique($query->skus));
        $ids = [] === $skus ? [] : $this->variants->of($skus);
        if ([] === $ids) {
            return new ImportStock($warehouses, []);
        }

        $stocks = [];
        foreach ($this->stock->findMany(array_values($ids)) as $item) {
            $stocks[$item->id()->toString()] = $item;
        }
        $units = $this->warehouses->unitsOf(array_values($ids));

        return new ImportStock($warehouses, array_map(static function (VariantId $id) use ($stocks, $units): ImportStockVariant {
            $key = $id->toString();
            $item = $stocks[$key] ?? null;

            return new ImportStockVariant($key, $item?->version(), $item?->physical() ?? 0, $item?->reserved() ?? 0, $units[$key] ?? []);
        }, $ids));
    }
}
