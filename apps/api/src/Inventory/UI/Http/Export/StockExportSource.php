<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http\Export;

use App\Inventory\Application\Port\CatalogSnapshots;
use App\Inventory\Application\Port\CategoryNotFound;
use App\Inventory\Application\Query\ExportStock;
use App\Inventory\Application\Query\GetWarehouse;
use App\Inventory\Application\Query\StockExportPage;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Inventory\Domain\Warehouse\WarehouseNotFound;
use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the stock list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per SKU and warehouse in the
 * format of the import of stock (I8), every warehouse (or the one of the `warehouseId` filter) with its units (0 without a row), the products from a snapshot of Catalog's index in the order of the id (E5), or with the `level` filter
 * from the stock records by product id ({@see ExportStock}); the stocks are read from the database with the page. A
 * variant without a SKU has no row, as the import could not name it. The sort of the list is accepted and has no effect.
 *
 * @implements ExportSource<StockExportQuery>
 */
final class StockExportSource implements ExportSource
{
    use HandleTrait;

    /** Attribute of StockVoter (Infrastructure): the source only knows its name. */
    private const string EXPORT_STOCK = 'EXPORT_STOCK';

    private const array LEVEL_LABELS = ['out_of_stock' => 'Bez stanu', 'low_stock' => 'Niski stan'];

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly CatalogSnapshots $snapshots,
    ) {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'stock';
    }

    public function attribute(): string
    {
        return self::EXPORT_STOCK;
    }

    public function fileName(): string
    {
        return 'stany';
    }

    public function header(): array
    {
        return ['sku', 'produkt', 'wariant', 'magazyn', 'stan_fizyczny', 'id_wariantu'];
    }

    public function filtersClass(): string
    {
        return StockExportQuery::class;
    }

    public function check(object $filters): void
    {
        $this->categoryName($filters);
        $this->warehouseName($filters);
    }

    public function describe(object $filters): array
    {
        $labels = [];
        if (null !== $filters->term()) {
            $labels[] = 'Szukaj: '.$filters->term();
        }
        $category = $this->categoryName($filters);
        if (null !== $category) {
            $labels[] = 'Kategoria: '.$category;
        }
        $warehouse = $this->warehouseName($filters);
        if (null !== $warehouse) {
            $labels[] = 'Magazyn: '.$warehouse;
        }
        if (null !== $filters->level()) {
            $labels[] = 'Poziom: '.(self::LEVEL_LABELS[$filters->level()] ?? $filters->level());
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $page = $this->handle(new ExportStock($filters->term(), $filters->category, $filters->level(), $cursor, $limit, $filters->warehouseId()));
        \assert($page instanceof StockExportPage);
        $rows = [];
        foreach ($page->items as $product) {
            foreach ($product->variants as $variant) {
                if ('' === $variant->sku) {
                    continue;
                }
                foreach ($page->warehouses as $warehouse) {
                    $units = $page->units[$variant->variantId][$warehouse->id] ?? 0;
                    $rows[] = [$variant->sku, $product->name, $variant->label, $warehouse->code, $units, $variant->variantId];
                }
            }
        }

        return new ExportPage($rows, $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor of the level filter holds no snapshot: releasing it does nothing.
        $this->snapshots->release($cursor);
    }

    /**
     * @throws ExportFilterNotFound when the category of the filters does not exist
     */
    private function categoryName(StockExportQuery $filters): ?string
    {
        if (null === $filters->category) {
            return null;
        }
        try {
            return $this->snapshots->categoryName($filters->category);
        } catch (CategoryNotFound $e) {
            throw new ExportFilterNotFound($e->getMessage());
        }
    }

    /**
     * @throws ExportFilterNotFound when the warehouse of the filters does not exist
     */
    private function warehouseName(StockExportQuery $filters): ?string
    {
        if (null === $filters->warehouseId()) {
            return null;
        }
        $warehouse = $this->handle(new GetWarehouse($filters->warehouseId()));
        if (!$warehouse instanceof WarehouseSummary) {
            throw new ExportFilterNotFound(new WarehouseNotFound()->getMessage());
        }

        return $warehouse->name;
    }
}
