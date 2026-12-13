<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/products/{publicId} on PostgreSQL (shop_test, rolled back after each test).
 */
final class ProductDetailsEndpointTest extends WebTestCase
{
    use Factories;

    private const string PRODUCT_ID = '0192f0c4-7c1a-7c4e-9a6e-000000000010';
    private const string BLACK_42 = 'c0000000-0000-4000-8000-000000000001';
    private const string WHITE_43 = 'a0000000-0000-4000-8000-000000000002';

    private KernelBrowser $client;
    private int $publicId;
    /** @var list<string> */
    private array $categoryIds = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $sport = CategoryFactory::createOne(['name' => 'Sport', 'slug' => 'sport']);
        $categories->save($sport);
        $shoes = CategoryFactory::createOne(['name' => 'Obuwie', 'slug' => 'obuwie', 'parent' => $sport]);
        $categories->save($shoes);
        $product = ProductFactory::createOne([
            'id' => self::PRODUCT_ID,
            'name' => 'Buty szosowe Asfalt',
            'shortDescription' => 'Lekkie buty na asfalt.',
            'mainCategory' => $shoes,
            'imageAlts' => ['Pierwsze', 'Drugie'],
            'variantAxes' => ['Kolor', 'Rozmiar'],
            'variants' => [
                ['id' => self::BLACK_42, 'values' => ['czarne', '42']],
                ['id' => self::WHITE_43, 'values' => ['białe', '43']],
            ],
        ]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
        $this->categoryIds = [$sport->id()->toString(), $shoes->id()->toString()];
        $this->publicId = $this->number(self::PRODUCT_ID);
    }

    public function testTheBodyIsTheProductDetails(): void
    {
        $body = $this->get('/api/v1/products/'.$this->publicId);

        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(['id', 'publicId', 'slug', 'name', 'shortDescription', 'brand', 'description', 'parameters', 'breadcrumb', 'images', 'zoomImages', 'variantAxes', 'variants'], array_keys($body));
        self::assertSame(['', '', []], [$body['brand'], $body['description'], $body['parameters']]);
        self::assertSame(self::PRODUCT_ID, $body['id']);
        self::assertSame($this->publicId, $body['publicId']);
        // The slug is worked out from the current name.
        self::assertSame('buty-szosowe-asfalt', $body['slug']);
        self::assertSame('Buty szosowe Asfalt', $body['name']);
        self::assertSame('Lekkie buty na asfalt.', $body['shortDescription']);
        self::assertSame([
            ['id' => $this->categoryIds[0], 'name' => 'Sport', 'path' => 'sport'],
            ['id' => $this->categoryIds[1], 'name' => 'Obuwie', 'path' => 'sport/obuwie'],
        ], $body['breadcrumb']);
        self::assertSame(['Kolor', 'Rozmiar'], $body['variantAxes']);
        self::assertSame(
            [
                ['variantId' => self::BLACK_42, 'label' => 'czarne, 42', 'values' => ['czarne', '42'], 'sku' => '', 'ean' => '', 'gtin' => ''],
                ['variantId' => self::WHITE_43, 'label' => 'białe, 43', 'values' => ['białe', '43'], 'sku' => '', 'ean' => '', 'gtin' => ''],
            ],
            $body['variants'],
        );
        self::assertIsArray($body['images']);
        self::assertSame(['Pierwsze', 'Drugie'], array_column($body['images'], 'alt'));
        $first = $body['images'][0];
        self::assertIsArray($first);
        self::assertSame(['alt', 'size', 'aspectRatio', 'variants'], array_keys($first));
        self::assertSame('product', $first['size']);
        self::assertIsArray($first['variants']);
        self::assertIsArray($first['variants']['webp']);
        self::assertSame([640, 960, 1280, 1600], array_column($first['variants']['webp'], 'width'));

        self::assertIsArray($body['zoomImages']);
        self::assertSame(['Pierwsze', 'Drugie'], array_column($body['zoomImages'], 'alt'));
        $firstZoom = $body['zoomImages'][0];
        self::assertIsArray($firstZoom);
        self::assertSame(['alt', 'size', 'variants'], array_keys($firstZoom));
        self::assertSame('zoom', $firstZoom['size']);
        self::assertIsArray($firstZoom['variants']);
        self::assertIsArray($firstZoom['variants']['webp']);
        self::assertSame([1280, 1920, 2560], array_column($firstZoom['variants']['webp'], 'width'));
        self::assertIsArray($firstZoom['variants']['webp'][1]);
        self::assertIsString($firstZoom['variants']['webp'][1]['url']);
        self::assertStringContainsString('/rs:fit:1920:0/', $firstZoom['variants']['webp'][1]['url']);

        $this->assertKeysMatchSchema($body, 'ProductDetails');
        $this->assertKeysMatchSchema($body['breadcrumb'][0], 'BreadcrumbItem');
        $this->assertKeysMatchSchema($body['variants'][0], 'ProductDetailsVariant');
        $this->assertKeysMatchSchema($first, 'ProductImage');
        $this->assertKeysMatchSchema($firstZoom, 'ZoomImage');
    }

    public function testTheBrandTheDescriptionAndTheParametersAreStoredAsTheProductHasThem(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $product = ProductFactory::createOne([
            'mainCategory' => $category,
            'brand' => 'Hallen',
            'description' => "Pierwszy akapit.\n\nDrugi akapit z <b>znacznikiem</b>.",
            'parameters' => [['name' => 'Liczba osób', 'value' => '4'], ['name' => 'Waga', 'value' => '2,4 kg']],
        ]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());

        $body = $this->get('/api/v1/products/'.$this->number($product->id()->toString()));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Hallen', $body['brand']);
        self::assertSame("Pierwszy akapit.\n\nDrugi akapit z <b>znacznikiem</b>.", $body['description']);
        self::assertSame([['name' => 'Liczba osób', 'value' => '4'], ['name' => 'Waga', 'value' => '2,4 kg']], $body['parameters']);
        $this->assertKeysMatchSchema($body, 'ProductDetails');
        $this->assertKeysMatchSchema($body['parameters'][0], 'ProductParameter');
    }

    public function testAProductWithoutImagesHasEmptyImagesAndZoomImages(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $product = ProductFactory::createOne(['mainCategory' => $category]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());

        $body = $this->get('/api/v1/products/'.$this->number($product->id()->toString()));

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $body['images']);
        self::assertSame([], $body['zoomImages']);
    }

    public function testTheSharedProductImageSchemaStillRequiresTheAspectRatio(): void
    {
        $components = $this->spec()['components'];
        self::assertIsArray($components);
        $schemas = $components['schemas'];
        self::assertIsArray($schemas);
        $productImage = $schemas['ProductImage'];
        $zoomImage = $schemas['ZoomImage'];
        self::assertIsArray($productImage);
        self::assertIsArray($zoomImage);
        self::assertIsArray($zoomImage['properties']);

        self::assertSame(['alt', 'size', 'aspectRatio', 'variants'], $productImage['required']);
        self::assertSame(['alt', 'size', 'variants'], $zoomImage['required']);
        self::assertArrayNotHasKey('aspectRatio', $zoomImage['properties']);
    }

    public function testTheOkResponseIsCachedByTheBrowserAndByVarnishAndTagged(): void
    {
        $this->get('/api/v1/products/'.$this->publicId);

        $headers = $this->client->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('public'));
        self::assertSame('60', $headers->getCacheControlDirective('max-age'));
        self::assertSame('3600', $headers->getCacheControlDirective('s-maxage'));
        self::assertFalse($headers->hasCacheControlDirective('no-store'));
        self::assertSame('catalog product-'.self::PRODUCT_ID, $headers->get('xkey'));
    }

    /**
     * The 404 of a number a product can have carries the tag of its page, so the publication of the product with the
     * number drops it; a number over 2^53 - 1 can never be given and has the catalog tag only.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function missingProducts(): iterable
    {
        yield 'unknown number' => ['/api/v1/products/9007199254740991', 'catalog product-page-9007199254740991'];
        yield 'number over 2^53 - 1' => ['/api/v1/products/9007199254740992', 'catalog'];
        yield 'number of 16 nines' => ['/api/v1/products/9999999999999999', 'catalog'];
    }

    #[DataProvider('missingProducts')]
    public function testAnUnknownNumberIsNotFound(string $path, string $xkey): void
    {
        $problem = $this->get($path);

        self::assertResponseStatusCodeSame(404);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(404, $problem['status']);
        self::assertSame('Produkt nie istnieje.', $problem['detail']);
        self::assertSame('Not Found', $problem['title']);
        $headers = $this->client->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('public'));
        self::assertSame('60', $headers->getCacheControlDirective('max-age'));
        self::assertFalse($headers->hasCacheControlDirective('s-maxage'));
        self::assertSame($xkey, $headers->get('xkey'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notNumbers(): iterable
    {
        yield 'zero' => ['0'];
        yield 'leading zero' => ['012'];
        yield 'negative' => ['-1'];
        yield 'seventeen digits' => ['12345678901234567'];
        yield 'a slug' => ['buty-szosowe-asfalt'];
        yield 'number and slug' => ['1-buty'];
        yield 'line break' => ['1%0A'];
    }

    #[DataProvider('notNumbers')]
    public function testAnAddressThatIsNoNumberIsNoRoute(string $segment): void
    {
        $this->client->request('GET', '/api/v1/products/'.$segment);

        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testADraftIsNotFoundLikeAnUnknownNumberAndTaggedWithItsPage(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $draft = ProductFactory::createOne(['mainCategory' => $category, 'imageAlts' => ['Kurtka'], 'status' => ProductStatus::Draft]);
        new DoctrineProductRepository($entityManager)->save($draft, null, null, new \DateTimeImmutable());
        $number = $this->number($draft->id()->toString());

        $draftProblem = $this->get('/api/v1/products/'.$number);
        $draftHeaders = [$this->client->getResponse()->headers->get('Cache-Control'), $this->client->getResponse()->headers->get('Content-Type')];
        $unknownProblem = $this->get('/api/v1/products/9007199254740991');

        self::assertResponseStatusCodeSame(404);
        self::assertSame($unknownProblem, $draftProblem);
        self::assertSame([$this->client->getResponse()->headers->get('Cache-Control'), $this->client->getResponse()->headers->get('Content-Type')], $draftHeaders);
        $this->get('/api/v1/products/'.$number);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('catalog product-page-'.$number, $this->client->getResponse()->headers->get('xkey'));
    }

    public function testOnlyTheReadOfOneProductIsARoute(): void
    {
        $this->client->request('POST', '/api/v1/products/'.$this->publicId);
        self::assertResponseStatusCodeSame(405);

        $this->client->request('GET', '/api/v1/products/'.$this->publicId.'/images');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAValidCustomerTokenIsAccepted(): void
    {
        $this->client->request('GET', '/api/v1/products/'.$this->publicId, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::customer()]);

        self::assertResponseStatusCodeSame(200);
    }

    public function testExportedSpecificationDescribesTheEndpoint(): void
    {
        $spec = $this->spec();
        self::assertIsArray($spec['paths']);
        self::assertArrayHasKey('/api/v1/products/{publicId}', $spec['paths']);
        $path = $spec['paths']['/api/v1/products/{publicId}'];
        self::assertIsArray($path);
        $operation = $path['get'];
        self::assertIsArray($operation);
        self::assertIsArray($operation['responses']);
        self::assertEqualsCanonicalizing(['200', '401', '404', '503'], array_keys($operation['responses']));
        $notFound = $operation['responses']['404'];
        self::assertIsArray($notFound);
        self::assertIsArray($notFound['content']);
        self::assertSame(['application/problem+json'], array_keys($notFound['content']));
    }

    public function testTheAdminSpecificationDoesNotDescribeTheEndpoint(): void
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['paths']);
        self::assertArrayNotHasKey('/api/v1/products/{publicId}', $spec['paths']);
    }

    private function number(string $productId): int
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $number = $entityManager->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [$productId]);
        self::assertIsInt($number);

        return $number;
    }

    /**
     * @return array<mixed>
     */
    private function spec(): array
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);

        return $spec;
    }

    /**
     * @param array<mixed> $object
     */
    private function assertKeysMatchSchema(array $object, string $schemaName): void
    {
        $spec = $this->spec();
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        $schema = $spec['components']['schemas'][$schemaName] ?? null;
        self::assertIsArray($schema, $schemaName.' must be in the exported specification.');
        self::assertIsArray($schema['properties']);
        self::assertIsArray($schema['required']);

        self::assertEqualsCanonicalizing(array_keys($schema['properties']), array_keys($object), $schemaName.' keys must match the schema.');
        self::assertEqualsCanonicalizing($schema['required'], array_keys($object), $schemaName.' requires every key.');
    }

    /**
     * @return array<mixed>
     */
    private function get(string $path): array
    {
        $this->client->request('GET', $path);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
