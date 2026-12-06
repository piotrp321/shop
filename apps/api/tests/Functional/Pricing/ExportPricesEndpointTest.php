<?php

declare(strict_types=1);

namespace App\Tests\Functional\Pricing;

use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Support\Csv\CsvExportRequest;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/prices/export on PostgreSQL (shop_test, rolled back after each test). The paging up to the limit
 * and the format are the shared mechanism's (CsvDownloadTest, CsvFormatTest); here: the rows of the price list.
 */
final class ExportPricesEndpointTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private Category $category;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager)->save($this->category);
    }

    public function testEveryVariantIsARowWithItsSkuAndGrossPriceInZlotyInTheOrderOfTheList(): void
    {
        $this->saveProduct('Przewodnik Tatry', [
            ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02', 'values' => ['twarda'], 'sku' => 'PT-T'],
            ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01', 'values' => ['miękka']],
        ]);
        $this->saveProduct('=Żel', [['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03', 'values' => [], 'sku' => 'ZEL-1']], axes: []);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02', 'gross' => 5490, 'taxClass' => 'standard', 'vatRateBp' => 2300]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03', 'gross' => 1200005, 'taxClass' => 'standard', 'vatRateBp' => 2300]);

        $body = $this->export('');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('text/csv; charset=utf-8', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('attachment; filename=ceny.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringStartsWith("\xEF\xBB\xBFsku;produkt;wariant;cena_brutto;id_wariantu\r\n", $body);
        $rows = CsvExportRequest::rows($body);
        // The order of the products is the list's (a collation question); the variants of one product keep theirs.
        sort($rows);
        self::assertSame([
            ';"Przewodnik Tatry";miękka;;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01',
            'PT-T;"Przewodnik Tatry";twarda;54,90;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02',
            "ZEL-1;'=Żel;;12000,05;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03",
        ], $rows);
        $written = CsvExportRequest::rows($body);
        self::assertLessThan(array_search(';"Przewodnik Tatry";miękka;;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01', $written, true), array_search('PT-T;"Przewodnik Tatry";twarda;54,90;0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02', $written, true), 'The variants of a product keep their order.');
    }

    public function testTheFiltersOfTheListApply(): void
    {
        $this->saveProduct('Namiot', [['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b04', 'values' => [], 'sku' => 'N-1']], axes: []);
        $this->saveProduct('Kurtka', [['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b05', 'values' => [], 'sku' => 'K-1']], axes: []);

        $body = $this->export('q=amio&sort=-name');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, substr_count($body, "\r\n") - 1);
        self::assertStringContainsString('N-1;Namiot;', $body);
    }

    public function testABadFilterIsA400BeforeTheFileStarts(): void
    {
        $this->client->request('GET', '/api/v1/admin/prices/export?sort=price', server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['support'])]);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('Sortowanie może mieć tylko wartość', json_encode(json_decode((string) $this->client->getResponse()->getContent(), true), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    public function testAnUnknownCategoryIsA404WithAPolishDetailBeforeTheFileStarts(): void
    {
        $this->client->request('GET', '/api/v1/admin/prices/export?category=0192a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['support'])]);

        self::assertResponseStatusCodeSame(404);
        $problem = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame('Kategoria nie istnieje.', $problem['detail'] ?? null);
    }

    public function testWithoutATokenItIsA401(): void
    {
        $this->client->request('GET', '/api/v1/admin/prices/export');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @param list<array{id: string, values: list<string>, sku?: string}> $variants
     * @param list<string>                                                $axes
     */
    private function saveProduct(string $name, array $variants, array $axes = ['Oprawa']): Product
    {
        $product = ProductFactory::createOne(['mainCategory' => $this->category, 'name' => $name, 'taxClass' => TaxClassCode::Standard, 'variantAxes' => $axes, 'variants' => $variants]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product;
    }

    private function export(string $query): string
    {
        return CsvExportRequest::get($this->client, '/api/v1/admin/prices/export'.('' === $query ? '' : '?'.$query), TestTokenFactory::staff(['support']));
    }
}
