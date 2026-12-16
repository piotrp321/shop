<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use App\Shared\Domain\Exception\TryAgainLater;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Integration\Catalog\Search\FailingBackofficeProductSource;
use App\Tests\Support\ProductListFallback;
use App\Tests\Support\Search\FaultingHttpClient;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/products, GET /api/v1/admin/products/{id} and GET /api/v1/admin/tax-classes on PostgreSQL.
 */
final class BackofficeProductsEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;
    use ProductAdminEndpointTestTrait;

    private const string UNKNOWN_ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function staffRoles(): iterable
    {
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffRoles')]
    public function testEveryStaffMemberReadsTheListTheViewAndTheTaxClasses(array $roles): void
    {
        $view = $this->createProduct();
        $token = self::staffWithRoles($roles);

        $this->api('GET', '/api/v1/admin/products', token: $token);
        self::assertResponseStatusCodeSame(200);
        $this->api('GET', '/api/v1/admin/products/'.self::string($view['id']), token: $token);
        self::assertResponseStatusCodeSame(200);
        $this->api('GET', '/api/v1/admin/tax-classes', token: $token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAMemberWithoutAStaffRoleReadsNothing(): void
    {
        $view = $this->createProduct();
        $token = TestTokenFactory::staff([]);

        $this->api('GET', '/api/v1/admin/products', token: $token);
        self::assertResponseStatusCodeSame(403);
        $this->api('GET', '/api/v1/admin/products/'.self::string($view['id']), token: $token);
        self::assertResponseStatusCodeSame(403);
        $this->api('GET', '/api/v1/admin/tax-classes', token: $token);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheListHoldsTheSummaryOfEachProduct(): void
    {
        $view = $this->createProduct(['variants' => [['variantId' => null, 'values' => ['M'], 'sku' => '', 'ean' => ''], ['variantId' => null, 'values' => ['L'], 'sku' => '', 'ean' => ''], ['variantId' => null, 'values' => ['XL'], 'sku' => '', 'ean' => '']]]);

        $body = $this->api('GET', '/api/v1/admin/products');

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertNull($body['next']);
        $items = self::list($body['items']);
        self::assertCount(1, $items);
        $item = $items[0];
        self::assertSame($view['id'], $item['id']);
        self::assertSame($view['code'], $item['code']);
        self::assertSame('Buty biegowe', $item['name']);
        self::assertSame([$view['publicId'], 'buty-biegowe'], [$item['publicId'], $item['slug']]);
        self::assertSame('draft', $item['status']);
        self::assertSame(['id' => $this->category->id()->toString(), 'name' => 'Obuwie'], $item['mainCategory']);
        self::assertSame(3, $item['variantCount']);
        self::assertSame($view['updatedAt'], $item['updatedAt']);
        self::assertIsArray($item['image']);
        self::assertSame('Buty z boku', $item['image']['alt']);
        self::assertSame('thumbnail', $item['image']['size']);
        self::assertSame('1:1', $item['image']['aspectRatio']);
        self::assertIsArray($item['image']['variants']);
        self::assertIsArray($item['image']['variants']['webp']);
        self::assertSame([96, 192], array_column($item['image']['variants']['webp'], 'width'));
        self::assertMatchesRegularExpression('#^https?://\S+$#', self::string(self::list($item['image']['variants']['webp'])[0]['url']));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/D', self::string($item['updatedAt']));
        $this->assertKeysMatchSchema($body, 'ProductListResponse');
        $this->assertKeysMatchSchema($item, 'ProductListItemResponse');
        $this->assertKeysMatchSchema($item['mainCategory'], 'ProductCategoryResponse');
        $this->assertKeysMatchSchema($item['image'], 'ImageViewResponse');
    }

    public function testWhileTheIndexFailsTheListComesFromTheDatabaseAndSaysSo(): void
    {
        $this->createProduct(['name' => 'Bidon 1']);
        $this->createProduct(['name' => 'Plecak']);
        ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);

        $body = $this->api('GET', '/api/v1/admin/products?q=bidon');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Bidon 1'], array_column(self::list($body['items']), 'name'));
        self::assertSame(['value' => 1, 'capped' => false], $body['total']);
        self::assertTrue($body['degraded']);
        $this->assertKeysMatchSchema($body, 'ProductListResponse');
        // The page of the database is enriched as the one of the index: a product without prices and reviews.
        $item = self::list($body['items'])[0];
        self::assertSame([null, false, null, null], [$item['price'], $item['purchasable'], $item['rating'], $item['publishedAt']]);
        $this->assertKeysMatchSchema($item, 'ProductListItemResponse');
    }

    public function testWhileTheIndexFailsTheFiltersOfTheOfferAndTheSortByPriceAreUnavailableWithRetryAfter(): void
    {
        $this->createProduct(['name' => 'Bidon 1']);
        ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);

        foreach (['availability=available', 'priceMin=100', 'brand=Halny', 'sort=-price'] as $query) {
            $body = $this->api('GET', '/api/v1/admin/products?'.$query);

            self::assertResponseStatusCodeSame(503, $query);
            self::assertResponseHeaderSame('Retry-After', '5', $query);
            self::assertSame('Filtry dostępności, ceny i marki oraz sortowanie po cenie są chwilowo niedostępne. Spróbuj ponownie za chwilę albo wyczyść te filtry.', $body['detail'], $query);
        }
    }

    public function testTheDegradationOfOneListIsNotTheStateOfTheNext(): void
    {
        $product = $this->createProduct(['name' => 'Bidon 1']);
        $http = ProductListFallback::over(self::getContainer(), FaultingHttpClient::REFUSED);
        self::assertTrue($this->api('GET', '/api/v1/admin/products')['degraded']);

        // The cluster is back: an answering index is no degradation. The page is the index's, which never got the product
        // of the database (other suites may have left their own products in the index of the tests).
        $http->fault = null;
        $body = $this->api('GET', '/api/v1/admin/products?perPage=25');

        self::assertFalse($body['degraded']);
        self::assertNotContains($product['id'], array_column(self::list($body['items']), 'id'));
    }

    public function testWhenTheIndexFailsAndTheTwoPlacesOfTheFallbackAreTakenTheListIsUnavailableWithRetryAfter(): void
    {
        $this->createProduct(['name' => 'Bidon 1']);
        ProductListFallback::over(self::getContainer(), FaultingHttpClient::REFUSED);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $connection->getParams();
        $first = DriverManager::getConnection($params, new DbalConfiguration());
        $second = DriverManager::getConnection($params, new DbalConfiguration());
        // What the framework logs (its ErrorListener, priority 0) is the exception of the event: a TryAgainLater is logged
        // at info (spec overload-protection, R2), so the refusal must not stay wrapped by the bus.
        $logged = null;
        $dispatcher = self::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$logged): void {
            $logged = $event->getThrowable();
        }, -1);

        try {
            new PostgresFallbackSlots($first)->run(function () use ($second): void {
                new PostgresFallbackSlots($second)->run(function (): void {
                    $this->api('GET', '/api/v1/admin/products');
                });
            });
        } finally {
            $first->close();
            $second->close();
        }

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('Lista produktów jest chwilowo przeciążona. Spróbuj ponownie za chwilę.', $this->decoded()['detail'] ?? null);
        self::assertInstanceOf(TryAgainLater::class, $logged);
    }

    public function testAFallbackQueryCancelledByTheTimeLimitIsUnavailableWithRetryAfter(): void
    {
        $driver = new class extends \Exception implements DriverExceptionInterface {
            public function __construct()
            {
                parent::__construct('ERROR: canceling statement due to statement timeout');
            }

            public function getSQLState(): string
            {
                return '57014';
            }
        };
        ProductListFallback::over(self::getContainer(), FaultingHttpClient::REFUSED, new FailingBackofficeProductSource(new DriverException($driver, null)));

        $this->api('GET', '/api/v1/admin/products');

        self::assertResponseStatusCodeSame(503);
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame('Zapytanie trwało zbyt długo i zostało przerwane. Spróbuj ponownie za chwilę.', $this->decoded()['detail'] ?? null);
    }

    public function testTheFirstPageHoldsTheTotalOfTheMatchingProductsAndLaterPagesNone(): void
    {
        $other = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager, new \App\Catalog\Infrastructure\SystemClock())->save($other);
        foreach (['Bidon A', 'Bidon B', 'Bidon C'] as $name) {
            $this->createProduct(['name' => $name]);
        }
        $this->publish($this->createProduct(['name' => 'Bidon D']));
        $this->createProduct(['name' => 'Bidon obcy', 'mainCategoryId' => $other->id()->toString()]);
        $this->createProduct(['name' => 'Plecak']);

        $all = $this->api('GET', '/api/v1/admin/products?perPage=2');
        $later = $this->api('GET', '/api/v1/admin/products?perPage=2&after='.self::string($all['next']));
        $drafts = $this->api('GET', '/api/v1/admin/products?status=draft&perPage=2');
        $byName = $this->api('GET', '/api/v1/admin/products?q=bidon&perPage=2');
        $byCategory = $this->api('GET', '/api/v1/admin/products?category='.$other->id()->toString());
        $none = $this->api('GET', '/api/v1/admin/products?q=nic-takiego');

        self::assertSame(['value' => 6, 'capped' => false], $all['total']);
        self::assertNull($later['total']);
        self::assertSame(['value' => 5, 'capped' => false], $drafts['total']);
        self::assertSame(['value' => 5, 'capped' => false], $byName['total']);
        self::assertSame(['value' => 1, 'capped' => false], $byCategory['total']);
        self::assertSame(['value' => 0, 'capped' => false], $none['total']);
        $this->assertKeysMatchSchema($all, 'ProductListResponse');
        $this->assertKeysMatchSchema($all['total'], 'BoundedCountResponse');
    }

    public function testImagesNoneListsExactlyTheProductsWithoutImagesAndCombinesWithSearchCategoryAndStatus(): void
    {
        $other = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager, new \App\Catalog\Infrastructure\SystemClock())->save($other);
        $this->createProduct(['name' => 'Bidon z fotką']);
        $this->publish($this->createProduct(['name' => 'Bidon opublikowany']));
        $this->createProduct(['name' => 'Bidon bez zdjęć', 'images' => []]);
        $this->createProduct(['name' => 'Bidon obcy bez zdjęć', 'images' => [], 'mainCategoryId' => $other->id()->toString()]);
        $this->createProduct(['name' => 'Plecak bez zdjęć', 'images' => []]);

        $none = $this->api('GET', '/api/v1/admin/products?images=none');
        $withName = $this->api('GET', '/api/v1/admin/products?images=none&q=bidon');
        $withCategory = $this->api('GET', '/api/v1/admin/products?images=none&category='.$other->id()->toString());
        $withStatus = $this->api('GET', '/api/v1/admin/products?images=none&status=published');
        $withDraft = $this->api('GET', '/api/v1/admin/products?images=none&status=draft&q=plecak');
        $all = $this->api('GET', '/api/v1/admin/products');

        self::assertSame(['Bidon bez zdjęć', 'Bidon obcy bez zdjęć', 'Plecak bez zdjęć'], array_column(self::list($none['items']), 'name'));
        self::assertSame([null, null, null], array_column(self::list($none['items']), 'image'));
        self::assertSame(['value' => 3, 'capped' => false], $none['total']);
        self::assertSame(['Bidon bez zdjęć', 'Bidon obcy bez zdjęć'], array_column(self::list($withName['items']), 'name'));
        self::assertSame(['Bidon obcy bez zdjęć'], array_column(self::list($withCategory['items']), 'name'));
        self::assertSame([], self::list($withStatus['items']));
        self::assertSame(['Plecak bez zdjęć'], array_column(self::list($withDraft['items']), 'name'));
        self::assertCount(5, self::list($all['items']));
    }

    public function testImagesNonePagesWithItsFilterAndKeepsTheSort(): void
    {
        foreach (['C', 'A', 'B'] as $letter) {
            $this->createProduct(['name' => 'Bez zdjęć '.$letter, 'images' => []]);
        }
        $this->createProduct(['name' => 'Ze zdjęciem']);

        $first = $this->api('GET', '/api/v1/admin/products?images=none&perPage=2');
        $second = $this->api('GET', '/api/v1/admin/products?images=none&perPage=2&after='.self::string($first['next']));
        $descending = $this->api('GET', '/api/v1/admin/products?images=none&sort=-name');

        self::assertSame(['Bez zdjęć A', 'Bez zdjęć B'], array_column(self::list($first['items']), 'name'));
        self::assertSame(['value' => 3, 'capped' => false], $first['total']);
        self::assertSame(['Bez zdjęć C'], array_column(self::list($second['items']), 'name'));
        self::assertNull($second['total']);
        self::assertSame(['Bez zdjęć C', 'Bez zdjęć B', 'Bez zdjęć A'], array_column(self::list($descending['items']), 'name'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function sources(): iterable
    {
        yield 'the index' => [false];
        yield 'the database' => [true];
    }

    #[DataProvider('sources')]
    public function testTheTermFindsTheProductOfThatCodeExactlyWhateverTheCaseBesidesTheNames(bool $fallback): void
    {
        $this->createProduct(['name' => 'Bidon 1', 'code' => 'P-7']);
        $this->createProduct(['name' => 'Kubek p-7', 'code' => 'KUBEK']);
        $this->createProduct(['name' => 'Plecak', 'code' => 'P-77']);
        if ($fallback) {
            ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);
        }

        $body = $this->api('GET', '/api/v1/admin/products?q=p-7');

        self::assertSame(['Bidon 1', 'Kubek p-7'], array_column(self::list($body['items']), 'name'));
        self::assertSame(['P-7', 'KUBEK'], array_column(self::list($body['items']), 'code'));
        self::assertSame(['value' => 2, 'capped' => false], $body['total']);
        self::assertSame($fallback, $body['degraded']);
    }

    /**
     * docs/features/stock-transfers/spec.md, A6: the exact SKU of a variant, by the rule of the SKU (so `bid-0042` finds
     * BID-0042), finds its product, also when the term is the code of another product too (both are found); a part of it
     * does not.
     */
    #[DataProvider('sources')]
    public function testTheTermFindsTheProductOfAVariantWithThatSku(bool $fallback): void
    {
        $view = $this->createProduct(['name' => 'Bidon 1']);
        $other = $this->createProduct(['name' => 'Kubek']);
        $this->createProduct(['name' => 'Talerz']);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement("UPDATE catalog_product_variant SET sku = 'BID-0042' WHERE id = (SELECT id FROM catalog_product_variant WHERE product_id = ? ORDER BY position LIMIT 1)", [$view['id']]);
        $connection->executeStatement("UPDATE catalog_product SET code = 'BID-0042' WHERE id = ?", [$other['id']]);
        if ($fallback) {
            ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);
        }

        $found = $this->api('GET', '/api/v1/admin/products?q=bid-0042');
        $part = $this->api('GET', '/api/v1/admin/products?q=BID-004');

        self::assertEqualsCanonicalizing(['Bidon 1', 'Kubek'], array_column(self::list($found['items']), 'name'));
        self::assertSame([], self::list($part['items']));
    }

    #[DataProvider('sources')]
    public function testTheTermFindsAProductStoredWithoutACodeByTheCodeOfItsId(bool $fallback): void
    {
        $view = $this->createProduct(['name' => 'Bidon 1']);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement('UPDATE catalog_product SET code = NULL WHERE id = ?', [$view['id']]);
        if ($fallback) {
            ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);
        }

        $body = $this->api('GET', '/api/v1/admin/products?q='.strtolower(\is_string($view['code']) ? $view['code'] : ''));

        self::assertSame(['Bidon 1'], array_column(self::list($body['items']), 'name'));
        self::assertSame([$view['code']], array_column(self::list($body['items']), 'code'));
    }

    public function testTheListFiltersByCategoryGivenInUpperCase(): void
    {
        $other = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager, new \App\Catalog\Infrastructure\SystemClock())->save($other);
        $this->createProduct(['name' => 'Bidon 1']);
        $this->createProduct(['name' => 'Bidon obcy', 'mainCategoryId' => $other->id()->toString()]);

        $upper = $this->api('GET', '/api/v1/admin/products?category='.strtoupper($other->id()->toString()));

        self::assertSame(['Bidon obcy'], array_column(self::list($upper['items']), 'name'));
    }

    public function testAnUnknownCategoryIsNotFound(): void
    {
        $this->api('GET', '/api/v1/admin/products?category='.self::UNKNOWN_ID);

        $this->assertProblem(404);
    }

    public function testTheViewHoldsEverythingTheFormNeeds(): void
    {
        $extra = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager, new \App\Catalog\Infrastructure\SystemClock())->save($extra);
        $created = $this->createProduct(['additionalCategoryIds' => [$extra->id()->toString()]]);

        $view = $this->api('GET', '/api/v1/admin/products/'.self::string($created['id']));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertSame($created, $view);
        self::assertSame(1, $view['version']);
        self::assertSame('draft', $view['status']);
        self::assertNull($view['firstPublishedAt']);
        self::assertIsInt($view['publicId']);
        self::assertSame(['Buty biegowe', 'buty-biegowe', 'Lekkie buty na szlak.'], [$view['name'], $view['slug'], $view['shortDescription']]);
        self::assertSame($this->category->id()->toString(), $view['mainCategoryId']);
        self::assertSame([$extra->id()->toString()], $view['additionalCategoryIds']);
        self::assertSame('standard', $view['taxClass']);
        self::assertSame(['Rozmiar'], $view['variantAxes']);
        // Without prices nothing can be bought: the preview says what the list says.
        self::assertSame([null, false, null], [$view['price'], $view['purchasable'], $view['rating']]);
        $images = self::list($view['images']);
        self::assertCount(1, $images);
        self::assertSame('Buty z boku', $images[0]['alt']);
        self::assertMatchesRegularExpression('#^originals/[a-f0-9]{64}\.jpg$#D', self::string($images[0]['key']));
        self::assertIsArray($images[0]['preview']);
        self::assertSame('thumbnail', $images[0]['preview']['size']);
        $variants = self::list($view['variants']);
        self::assertSame([['M'], ['L']], array_column($variants, 'values'));
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/D', self::string($variants[0]['variantId']));
        $this->assertKeysMatchSchema($view, 'ProductEditViewResponse');
        $this->assertKeysMatchSchema($images[0], 'ProductEditImageResponse');
        $this->assertKeysMatchSchema($variants[0], 'ProductEditVariantResponse');
    }

    public function testTheViewOfAnUnknownProductIsNotFound(): void
    {
        $this->api('GET', '/api/v1/admin/products/'.self::UNKNOWN_ID);

        $this->assertProblem(404, null, 'Produkt nie istnieje.');
    }

    public function testTheViewOfSomethingThatIsNoIdIsNotFound(): void
    {
        $this->api('GET', '/api/v1/admin/products/not-an-id');

        $this->assertProblem(404);
    }

    public function testTheTaxClassesAreListedWithPolishNames(): void
    {
        $classes = $this->api('GET', '/api/v1/admin/tax-classes');

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertTrue(array_is_list($classes));
        self::assertSame(array_map(static fn (TaxClassCode $code): string => $code->value, TaxClassCode::cases()), array_column($classes, 'code'));
        self::assertSame(['code' => 'printed_book', 'name' => 'Książki drukowane'], $classes[1]);
        $this->assertKeysMatchSchema(self::list($classes)[0], 'TaxClassResponse');
    }
}
