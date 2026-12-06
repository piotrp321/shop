<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Csv\CsvExportRequest;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/products/export on PostgreSQL (shop_test, rolled back after each test). The paging up to the
 * limit and the format are the shared mechanism's (CsvDownloadTest, CsvFormatTest); here: the rows of the product list
 * with their texts.
 */
final class ExportProductsEndpointTest extends WebTestCase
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
        $this->category = CategoryFactory::createOne(['name' => 'Kajaki']);
        new DoctrineCategoryRepository($this->entityManager)->save($this->category);
    }

    public function testEveryProductIsARowWithItsTextsAndAMultiLineDescriptionStaysInOneCell(): void
    {
        $kayak = $this->saveProduct(['name' => 'Kajak', 'slug' => 'kajak', 'brand' => 'Rzeka', 'shortDescription' => 'Lekki', 'description' => "Pierwsza linia\nDruga; z \"cudzysłowem\"", 'status' => ProductStatus::Draft]);

        $body = $this->export('', ['marketing']);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('attachment; filename=produkty.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame(
            "\xEF\xBB\xBFid;nazwa;marka;krotki_opis;opis;status;kategoria_glowna;slug;warianty\r\n"
            .$kayak.";Kajak;Rzeka;Lekki;\"Pierwsza linia\nDruga; z \"\"cudzysłowem\"\"\";draft;Kajaki;kajak;1\r\n",
            $body,
        );
    }

    public function testTheFiltersOfTheListApply(): void
    {
        $this->saveProduct(['name' => 'Kajak', 'status' => ProductStatus::Draft]);
        $published = $this->saveProduct(['name' => 'Wiosło', 'status' => ProductStatus::Published]);

        $body = $this->export('status=published&sort=-updatedAt', ['support']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$published], array_map(static fn (string $row): string => explode(';', $row)[0], CsvExportRequest::rows($body)));
    }

    public function testABadFilterIsA400BeforeTheFileStarts(): void
    {
        $this->export('images=all', ['admin']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('application/problem+json', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testWithoutATokenItIsA401AndWithoutAStaffRoleA403(): void
    {
        $this->client->request('GET', '/api/v1/admin/products/export');
        self::assertResponseStatusCodeSame(401);

        $this->export('', []);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return string the id of the product
     */
    private function saveProduct(array $attributes): string
    {
        $product = ProductFactory::createOne(['mainCategory' => $this->category, ...$attributes]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product->id()->toString();
    }

    /**
     * @param list<string> $roles
     */
    private function export(string $query, array $roles): string
    {
        return CsvExportRequest::get($this->client, '/api/v1/admin/products/export'.('' === $query ? '' : '?'.$query), TestTokenFactory::staff($roles));
    }
}
