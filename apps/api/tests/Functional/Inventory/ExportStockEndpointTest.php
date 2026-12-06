<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Csv\CsvExportRequest;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/stock/export on PostgreSQL (shop_test, rolled back after each test). The paging up to the limit
 * and the format are the shared mechanism's (CsvDownloadTest, CsvFormatTest); here: the rows of the stock list.
 */
final class ExportStockEndpointTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private Category $category;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager)->save($this->category);
    }

    public function testEveryVariantIsARowWithItsSkuAndStockOrEmptyCellsWithoutAStock(): void
    {
        $kayak = $this->saveProduct('Kajak', [
            ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01', 'values' => ['zielony'], 'sku' => 'KAJ-Z'],
            ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02', 'values' => ['żółty']],
        ]);
        $this->record($kayak, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01', 10, 4);

        $body = $this->export('', ['warehouse']);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('attachment; filename=stany.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringStartsWith("\xEF\xBB\xBFsku;produkt;wariant;stan_fizyczny;zarezerwowane;dostepne;id_wariantu\r\n", $body);
        self::assertSame([
            'KAJ-Z;Kajak;zielony;10;4;6;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01',
            ';Kajak;żółty;;;;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02',
        ], CsvExportRequest::rows($body));
    }

    public function testALevelExportsTheProductsOfThatLevelWithAllTheirVariants(): void
    {
        $kayak = $this->saveProduct('Kajak', [
            ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03', 'values' => ['zielony'], 'sku' => 'KAJ-Z'],
            ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b04', 'values' => ['żółty'], 'sku' => 'KAJ-Y'],
        ]);
        $tent = $this->saveProduct('Namiot', [['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b05', 'values' => ['2'], 'sku' => 'NAM']]);
        $this->record($kayak, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03', 0, 0);
        $this->record($kayak, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b04', 50, 0);
        $this->record($tent, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b05', 50, 0);

        $body = $this->export('level=out_of_stock', ['support']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['KAJ-Z', 'KAJ-Y'], array_map(static fn (string $row): string => explode(';', $row)[0], CsvExportRequest::rows($body)));
    }

    public function testALevelWithASearchIsA400BeforeTheFileStarts(): void
    {
        $this->export('level=out_of_stock&q=kajak', ['admin']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('application/problem+json', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testAnUnknownCategoryIsA404WithAPolishDetailBeforeTheFileStarts(): void
    {
        $this->export('category=0192a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', ['admin']);

        self::assertResponseStatusCodeSame(404);
        $problem = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame('Kategoria nie istnieje.', $problem['detail'] ?? null);
    }

    public function testWithoutATokenItIsA401(): void
    {
        $this->client->request('GET', '/api/v1/admin/stock/export');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @param list<array{id: string, values: list<string>, sku?: string}> $variants
     */
    private function saveProduct(string $name, array $variants): Product
    {
        $product = ProductFactory::createOne(['mainCategory' => $this->category, 'name' => $name, 'variantAxes' => ['Kolor'], 'variants' => $variants]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product;
    }

    private function record(Product $product, string $variantId, int $physical, int $reserved): void
    {
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at) VALUES (?, ?, ?, ?, 1, now())',
            [$variantId, $product->id()->toString(), $physical, $reserved],
        );
    }

    /**
     * @param list<string> $roles
     */
    private function export(string $query, array $roles): string
    {
        return CsvExportRequest::get($this->client, '/api/v1/admin/stock/export'.('' === $query ? '' : '?'.$query), TestTokenFactory::staff($roles));
    }
}
