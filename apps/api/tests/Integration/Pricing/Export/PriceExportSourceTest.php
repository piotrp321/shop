<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\Application\Port\CatalogSnapshots;
use App\Pricing\UI\Http\Export\PriceExportQuery;
use App\Pricing\UI\Http\Export\PriceExportSource;
use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Support\Search\IndexesProducts;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The export of prices (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E5) on shop_test (rolled back after each
 * test) and the index of the tests: the products of a snapshot of Catalog's index in the order of the id, their prices read
 * with the page. Each test has its own category, so the products other tests left in the index are outside its filter.
 */
final class PriceExportSourceTest extends KernelTestCase
{
    use Factories;
    use IndexesProducts;

    private EntityManagerInterface $entityManager;
    private PriceExportSource $source;
    private Category $category;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $snapshots = self::getContainer()->get(CatalogSnapshots::class);
        \assert($snapshots instanceof CatalogSnapshots);
        $this->source = new PriceExportSource($bus, $snapshots);
        // A random id, not the seeded faker's: the index of the tests keeps the products of earlier runs under the id of their category.
        $this->category = CategoryFactory::createOne(['id' => Uuid::v7()->toRfc4122(), 'name' => 'Przewodniki']);
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($this->category);
    }

    public function testEveryVariantIsARowWithItsSkuAndGrossPriceInZlotyTheProductsInTheOrderOfTheId(): void
    {
        $guide = $this->saveProduct('Przewodnik Tatry', [
            ['id' => Uuid::v7()->toRfc4122(), 'values' => ['twarda'], 'sku' => 'PT-T'],
            ['id' => Uuid::v7()->toRfc4122(), 'values' => ['miękka']],
        ]);
        $gel = $this->saveProduct('=Żel', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'ZEL-1']], axes: []);
        [$hard, $soft] = $this->variantsOf($guide);
        [$gelVariant] = $this->variantsOf($gel);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $hard, 'gross' => 5490, 'taxClass' => 'standard', 'vatRateBp' => 2300]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $gelVariant, 'gross' => 1200005, 'taxClass' => 'standard', 'vatRateBp' => 2300]);
        $this->indexProducts([$guide, $gel]);

        $rows = $this->export(new PriceExportQuery(category: $this->category->id()->toString(), sort: '-name'), 10);

        $guideRows = [['PT-T', 'Przewodnik Tatry', 'twarda', '54,90', $hard], ['', 'Przewodnik Tatry', 'miękka', null, $soft]];
        $gelRows = [['ZEL-1', '=Żel', '', '12000,05', $gelVariant]];
        self::assertSame(strcmp($guide, $gel) < 0 ? [...$guideRows, ...$gelRows] : [...$gelRows, ...$guideRows], $rows);
        self::assertSame(['sku', 'produkt', 'wariant', 'cena_brutto', 'id_wariantu'], $this->source->header());
        self::assertSame(['prices', 'ceny', PermissionCatalog::PRICING_PRICES_EXPORT], [$this->source->type(), $this->source->fileName(), $this->source->attribute()]);
    }

    public function testThePagesReadOneSnapshotWithoutTheProductsAddedAfterItAndThePricesAsTheyAreWhenThePageIsRead(): void
    {
        $products = [];
        foreach (range(1, 5) as $number) {
            $products[] = $this->saveProduct('Mapa '.$number, [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'M-'.$number]], axes: []);
        }
        $this->indexProducts($products);
        sort($products);
        $filters = new PriceExportQuery(category: $this->category->id()->toString());

        $first = $this->source->page($filters, null, new \DateTimeImmutable(), 2);
        $added = $this->saveProduct('Mapa dodana', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'M-X']], axes: []);
        $this->indexProducts([$added]);
        [$last] = $this->variantsOf($products[4]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $last, 'gross' => 990, 'taxClass' => 'standard', 'vatRateBp' => 2300]);

        $pages = [$first];
        $cursor = $first->cursor;
        do {
            $page = $this->source->page($filters, $cursor, new \DateTimeImmutable(), 2);
            $pages[] = $page;
            $cursor = $page->cursor;
        } while (!$page->ended && \count($pages) < 10);
        $this->source->close($cursor);

        $rows = array_merge(...array_map(static fn (ExportPage $page): array => $page->rows, $pages));
        self::assertSame(array_merge(...array_map($this->variantsOf(...), $products)), array_column($rows, 4), 'the variants of the snapshot, once, without the product added after the first page');
        self::assertSame('9,90', $rows[4][3], 'the price stored after the snapshot was opened');
    }

    public function testTheStatusAndImagesFiltersOfTheProductListLimitTheFileLikeTheList(): void
    {
        $draftWithoutImages = $this->saveProduct('Mapa szkic', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'MS-1']], axes: [], status: ProductStatus::Draft);
        $publishedWithoutImages = $this->saveProduct('Mapa bez zdjęć', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'MB-1']], axes: []);
        $publishedWithImages = $this->saveProduct('Mapa ze zdjęciem', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'MZ-1']], axes: [], imageAlts: ['okładka']);
        $this->indexProducts([$draftWithoutImages, $publishedWithoutImages, $publishedWithImages]);
        $category = $this->category->id()->toString();
        $skus = fn (PriceExportQuery $filters): array => array_column($this->export($filters, 10), 0);

        self::assertSame(['MS-1'], $skus(new PriceExportQuery(category: $category, status: 'draft')));
        self::assertEqualsCanonicalizing(['MB-1', 'MZ-1'], $skus(new PriceExportQuery(category: $category, status: 'published')));
        self::assertEqualsCanonicalizing(['MS-1', 'MB-1'], $skus(new PriceExportQuery(category: $category, images: 'none')));
        self::assertSame(['MB-1'], $skus(new PriceExportQuery(q: 'mapa', category: $category, status: 'published', images: 'none')));
    }

    public function testTheOfferFiltersOfTheProductListLimitTheFileAndAreDescribed(): void
    {
        $halny = $this->saveProduct('Mapa Halny', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'MH-1']], axes: [], brand: 'Halny');
        $kross = $this->saveProduct('Mapa Kross', [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'MK-1']], axes: [], brand: 'Kross');
        $this->indexProducts([$halny, $kross]);
        $category = $this->category->id()->toString();

        self::assertSame(['MH-1'], array_column($this->export(new PriceExportQuery(category: $category, brand: 'Halny'), 10), 0));
        self::assertSame([], $this->export(new PriceExportQuery(category: $category, availability: 'available'), 10), 'a product without a price is not available');
        self::assertSame(
            ['Dostępność: Niedostępne', 'Cena: od 10,00 zł', 'Marka: Halny, Kross'],
            $this->source->describe(new PriceExportQuery(availability: 'unavailable', priceMin: '1000', brand: "Halny\nKross")),
        );
    }

    public function testAnUnknownCategoryIsNotFoundAndTheFiltersAreDescribedInPolish(): void
    {
        try {
            $this->source->check(new PriceExportQuery(category: Uuid::v4()->toRfc4122()));
            self::fail('An unknown category passed the check.');
        } catch (ExportFilterNotFound $e) {
            self::assertSame('Kategoria nie istnieje.', $e->polishMessage);
        }

        self::assertSame(
            ['Szukaj: mapa', 'Kategoria: Przewodniki', 'Status: Opublikowany', 'Zdjęcia: Bez zdjęć'],
            $this->source->describe(new PriceExportQuery(q: 'mapa', category: $this->category->id()->toString(), status: 'published', sort: 'name', images: 'none')),
        );
        self::assertSame([], $this->source->describe(new PriceExportQuery()));
    }

    /**
     * @return list<list<string|int|null>>
     */
    private function export(PriceExportQuery $filters, int $limit): array
    {
        $rows = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->source->page($filters, $cursor, new \DateTimeImmutable(), max(1, $limit));
            $rows = [...$rows, ...$page->rows];
            $cursor = $page->cursor;
        } while (!$page->ended && ++$pages < 20);
        $this->source->close($cursor);

        return $rows;
    }

    /**
     * @param list<array{id: string, values: list<string>, sku?: string}> $variants
     * @param list<string>                                                $axes
     * @param list<string>                                                $imageAlts
     */
    private function saveProduct(string $name, array $variants, array $axes = ['Oprawa'], ProductStatus $status = ProductStatus::Published, array $imageAlts = [], string $brand = ''): string
    {
        $product = ProductFactory::createOne(['mainCategory' => $this->category, 'name' => $name, 'taxClass' => TaxClassCode::Standard, 'variantAxes' => $axes, 'variants' => $variants, 'status' => $status, 'imageAlts' => $imageAlts, 'brand' => $brand]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product->id()->toString();
    }

    /**
     * @return list<string> the ids of the product's variants, in their order
     */
    private function variantsOf(string $productId): array
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        /** @var list<string> */
        return $connection->fetchFirstColumn('SELECT id FROM catalog_product_variant WHERE product_id = ? ORDER BY position', [$productId]);
    }
}
