<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Inventory\Application\Port\CatalogSnapshots;
use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\UI\Http\Export\StockExportQuery;
use App\Inventory\UI\Http\Export\StockExportSource;
use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Search\IndexesProducts;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The export of stock (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4, E5) on shop_test (rolled back after each
 * test) and the index of the tests: without a level the products of a snapshot of Catalog's index, with a level those of
 * the stock records by product id; the stocks read with the page. Each test has its own category, so the products other
 * tests left in the index are outside its filter.
 */
final class StockExportSourceTest extends KernelTestCase
{
    use Factories;
    use IndexesProducts;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private StockExportSource $source;
    private Category $category;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $snapshots = self::getContainer()->get(CatalogSnapshots::class);
        \assert($snapshots instanceof CatalogSnapshots);
        $this->source = new StockExportSource($bus, $snapshots);
        // A random id, not the seeded faker's: the index of the tests keeps the products of earlier runs under the id of their category.
        $this->category = CategoryFactory::createOne(['id' => Uuid::v7()->toRfc4122(), 'name' => 'Kajaki']);
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($this->category);
    }

    public function testEachSkuIsARowPerWarehouseInTheFormatOfTheImportAndAVariantWithoutASkuIsLeftOut(): void
    {
        $krakow = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'KRAKOW', 'Kraków', 2, 1)", [$krakow]);
        $kayak = $this->saveProduct('Kajak', [['values' => ['zielony'], 'sku' => 'KAJ-Z'], ['values' => ['niebieski'], 'sku' => 'KAJ-N'], ['values' => ['żółty']]]);
        [$green, $blue, $yellow] = $this->variantsOf($kayak);
        $this->record($kayak, $green, 10, 4);
        $this->record($kayak, $yellow, 3, 0);
        $this->connection->executeStatement('INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) VALUES (?, ?, 5)', [$blue, $krakow]);
        $this->indexProducts([$kayak]);

        self::assertSame(
            [
                ['KAJ-Z', 'Kajak', 'zielony', 'GLOWNY', 10, $green], ['KAJ-Z', 'Kajak', 'zielony', 'KRAKOW', 0, $green],
                ['KAJ-N', 'Kajak', 'niebieski', 'GLOWNY', 0, $blue], ['KAJ-N', 'Kajak', 'niebieski', 'KRAKOW', 5, $blue],
            ],
            $this->export(new StockExportQuery(category: $this->category->id()->toString(), sort: '-name'), 10),
        );
        self::assertSame(
            [['KAJ-Z', 'Kajak', 'zielony', 'KRAKOW', 0, $green], ['KAJ-N', 'Kajak', 'niebieski', 'KRAKOW', 5, $blue]],
            $this->export(new StockExportQuery(category: $this->category->id()->toString(), warehouseId: strtoupper($krakow)), 10),
            'the list scoped to a warehouse exports the rows of that warehouse only',
        );
        self::assertSame(['Magazyn: Kraków'], $this->source->describe(new StockExportQuery(warehouseId: $krakow)));
        $directory = self::getContainer()->get(WarehouseDirectory::class);
        \assert($directory instanceof WarehouseDirectory);
        $variants = [VariantId::fromString($green), VariantId::fromString($blue)];
        self::assertSame([$blue => [$krakow => 5]], $directory->unitsOf($variants, WarehouseId::fromString($krakow)), 'the read of a warehouse takes only its rows');
        self::assertEqualsCanonicalizing([$green => [Warehouse::MAIN_ID => 10], $blue => [$krakow => 5]], $directory->unitsOf($variants));
        self::assertSame(['sku', 'produkt', 'wariant', 'magazyn', 'stan_fizyczny', 'id_wariantu'], $this->source->header());
        self::assertSame(['stock', 'stany', PermissionCatalog::INVENTORY_STOCK_EXPORT], [$this->source->type(), $this->source->fileName(), $this->source->attribute()]);
    }

    public function testThePagesReadOneSnapshotWithoutTheProductsAddedAfterIt(): void
    {
        $products = [];
        foreach (range(1, 5) as $number) {
            $products[] = $this->saveProduct('Wiosło '.$number, [['values' => ['czarny'], 'sku' => 'W-'.$number]]);
        }
        $this->indexProducts($products);
        sort($products);
        $filters = new StockExportQuery(category: $this->category->id()->toString());

        $first = $this->source->page($filters, null, new \DateTimeImmutable(), 2);
        $added = $this->saveProduct('Wiosło dodane', [['values' => ['czarny'], 'sku' => 'W-X']]);
        $this->indexProducts([$added]);

        self::assertSame(array_merge(...array_map($this->variantsOf(...), $products)), array_column($this->rest($filters, $first), 5));
    }

    public function testALevelExportsTheProductsOfThatLevelByIdWithAllTheirVariantsOnceAcrossPages(): void
    {
        $ids = [];
        foreach (range(1, 5) as $number) {
            $product = $this->saveProduct('Namiot '.$number, [['values' => ['zielony'], 'sku' => 'N-'.$number.'-Z'], ['values' => ['żółty'], 'sku' => 'N-'.$number.'-Y']]);
            [$green, $yellow] = $this->variantsOf($product);
            $this->record($product, $green, 3 === $number ? 50 : 0, 0);
            $this->record($product, $yellow, 50, 0);
            $ids[] = $product;
        }
        $atLevel = array_values(array_filter($ids, static fn (string $id): bool => $id !== $ids[2]));
        sort($atLevel);
        $filters = new StockExportQuery(level: 'out_of_stock');

        $first = $this->source->page($filters, null, new \DateTimeImmutable(), 2);
        self::assertFalse($first->ended);
        // A product of an earlier page that leaves the level changes nothing: the keyset reads each product once.
        $this->connection->executeStatement('UPDATE inventory_stock_item SET physical = 50 WHERE product_id = ?', [$atLevel[0]]);
        $rows = $this->rest($filters, $first);

        self::assertSame(array_merge(...array_map($this->variantsOf(...), $atLevel)), array_column($rows, 5));
        self::assertSame(0, $rows[2][4], 'the stock of the green variant of the second product');
    }

    public function testAnUnknownCategoryIsNotFoundAndTheFiltersAreDescribedInPolish(): void
    {
        try {
            $this->source->check(new StockExportQuery(category: Uuid::v4()->toRfc4122()));
            self::fail('An unknown category passed the check.');
        } catch (ExportFilterNotFound $e) {
            self::assertSame('Kategoria nie istnieje.', $e->polishMessage);
        }
        try {
            $this->source->check(new StockExportQuery(warehouseId: Uuid::v4()->toRfc4122()));
            self::fail('An unknown warehouse passed the check.');
        } catch (ExportFilterNotFound $e) {
            self::assertSame('Magazyn nie istnieje.', $e->polishMessage);
        }

        self::assertSame(['Szukaj: kajak', 'Kategoria: Kajaki'], $this->source->describe(new StockExportQuery(q: 'kajak', category: $this->category->id()->toString())));
        self::assertSame(['Poziom: Niski stan'], $this->source->describe(new StockExportQuery(level: 'low_stock')));
        self::assertSame([], $this->source->describe(new StockExportQuery()));
    }

    /**
     * The rows of the first page and of the pages after it, the snapshot released at the end.
     *
     * @return list<list<string|int|null>>
     */
    private function rest(StockExportQuery $filters, ExportPage $first): array
    {
        $rows = $first->rows;
        $page = $first;
        $pages = 1;
        while (!$page->ended && $pages++ < 20) {
            $page = $this->source->page($filters, $page->cursor, new \DateTimeImmutable(), 2);
            $rows = [...$rows, ...$page->rows];
        }
        $this->source->close($page->cursor);

        return $rows;
    }

    /**
     * @return list<list<string|int|null>>
     */
    private function export(StockExportQuery $filters, int $limit): array
    {
        return $this->rest($filters, $this->source->page($filters, null, new \DateTimeImmutable(), max(1, $limit)));
    }

    /**
     * @param list<array{values: list<string>, sku?: string}> $variants
     */
    private function saveProduct(string $name, array $variants): string
    {
        $product = ProductFactory::createOne([
            'mainCategory' => $this->category, 'name' => $name, 'variantAxes' => ['Kolor'],
            'variants' => array_map(static fn (array $variant): array => ['id' => Uuid::v7()->toRfc4122(), ...$variant], $variants),
        ]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product->id()->toString();
    }

    private function record(string $productId, string $variantId, int $physical, int $reserved): void
    {
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at) VALUES (?, ?, ?, ?, 1, now())',
            [$variantId, $productId, $physical, $reserved],
        );
        $this->connection->executeStatement('INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) VALUES (?, ?, ?)', [$variantId, Warehouse::MAIN_ID, $physical]);
    }

    /**
     * @return list<string> the ids of the product's variants, in their order
     */
    private function variantsOf(string $productId): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT id FROM catalog_product_variant WHERE product_id = ? ORDER BY position', [$productId]);
    }
}
