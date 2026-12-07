<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use App\Shared\Domain\Exception\TryAgainLater;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Integration\Catalog\Search\FailingBackofficeProductSource;
use App\Tests\Support\ProductListFallback;
use App\Tests\Support\Search\FaultingHttpClient;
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
    use ProductAdminEndpointTestTrait;

    private const string UNKNOWN_ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function staffRoles(): iterable
    {
        yield 'admin' => [['admin']];
        yield 'marketing' => [['marketing']];
        yield 'support' => [['support']];
        yield 'warehouse' => [['warehouse']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffRoles')]
    public function testEveryStaffMemberReadsTheListTheViewAndTheTaxClasses(array $roles): void
    {
        $view = $this->createProduct();
        $token = TestTokenFactory::staff($roles);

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
        self::assertSame('buty-biegowe', $item['slug']);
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

    public function testAProductWithoutImagesHasNoImage(): void
    {
        $this->createProduct(['images' => []]);

        $items = self::list($this->api('GET', '/api/v1/admin/products')['items']);

        self::assertNull($items[0]['image']);
    }

    public function testAnEmptyCatalogGivesAnEmptyList(): void
    {
        self::assertSame(['items' => [], 'next' => null, 'total' => ['value' => 0, 'capped' => false], 'degraded' => false], $this->api('GET', '/api/v1/admin/products'));
    }

    public function testWhileTheIndexFailsTheListComesFromTheDatabaseAndSaysSo(): void
    {
        $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1']);
        $this->createProduct(['name' => 'Plecak', 'slug' => 'plecak']);
        ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);

        $body = $this->api('GET', '/api/v1/admin/products?q=bidon');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Bidon 1'], array_column(self::list($body['items']), 'name'));
        self::assertSame(['value' => 1, 'capped' => false], $body['total']);
        self::assertTrue($body['degraded']);
        $this->assertKeysMatchSchema($body, 'ProductListResponse');
    }

    public function testTheDegradationOfOneListIsNotTheStateOfTheNext(): void
    {
        $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1']);
        $http = ProductListFallback::over(self::getContainer(), FaultingHttpClient::REFUSED);
        self::assertTrue($this->api('GET', '/api/v1/admin/products')['degraded']);

        // The cluster is back (and has nothing indexed in the tests): an answering index is no degradation.
        $http->fault = null;
        $body = $this->api('GET', '/api/v1/admin/products?perPage=25');

        self::assertFalse($body['degraded']);
        self::assertSame([], $body['items']);
    }

    public function testWhenTheIndexFailsAndTheTwoPlacesOfTheFallbackAreTakenTheListIsUnavailableWithRetryAfter(): void
    {
        $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1']);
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

    public function testTheListFiltersByStatusWithKeysetPaging(): void
    {
        foreach (['Szkic A', 'Szkic B', 'Szkic C'] as $name) {
            $this->createProduct(['name' => $name, 'slug' => '']);
        }
        foreach (['Opublikowany A', 'Opublikowany B'] as $name) {
            $this->publish($this->createProduct(['name' => $name, 'slug' => '']));
        }

        $first = $this->api('GET', '/api/v1/admin/products?status=draft&perPage=2');
        $second = $this->api('GET', '/api/v1/admin/products?status=draft&perPage=2&after='.self::string($first['next']));
        $published = $this->api('GET', '/api/v1/admin/products?status=published');

        self::assertSame(['Szkic A', 'Szkic B'], array_column(self::list($first['items']), 'name'));
        self::assertSame(['Szkic C'], array_column(self::list($second['items']), 'name'));
        self::assertNull($second['next']);
        self::assertSame(['Opublikowany A', 'Opublikowany B'], array_column(self::list($published['items']), 'name'));
        self::assertSame(['published', 'published'], array_column(self::list($published['items']), 'status'));
        self::assertCount(5, self::list($this->api('GET', '/api/v1/admin/products')['items']));
    }

    public function testTheFirstPageHoldsTheTotalOfTheMatchingProductsAndLaterPagesNone(): void
    {
        $other = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager)->save($other);
        foreach (['Bidon A', 'Bidon B', 'Bidon C'] as $name) {
            $this->createProduct(['name' => $name, 'slug' => '']);
        }
        $this->publish($this->createProduct(['name' => 'Bidon D', 'slug' => '']));
        $this->createProduct(['name' => 'Bidon obcy', 'slug' => '', 'mainCategoryId' => $other->id()->toString()]);
        $this->createProduct(['name' => 'Plecak', 'slug' => '']);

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
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager)->save($other);
        $this->createProduct(['name' => 'Bidon z fotką', 'slug' => '']);
        $this->publish($this->createProduct(['name' => 'Bidon opublikowany', 'slug' => '']));
        $this->createProduct(['name' => 'Bidon bez zdjęć', 'slug' => '', 'images' => []]);
        $this->createProduct(['name' => 'Bidon obcy bez zdjęć', 'slug' => '', 'images' => [], 'mainCategoryId' => $other->id()->toString()]);
        $this->createProduct(['name' => 'Plecak bez zdjęć', 'slug' => '', 'images' => []]);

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
            $this->createProduct(['name' => 'Bez zdjęć '.$letter, 'slug' => '', 'images' => []]);
        }
        $this->createProduct(['name' => 'Ze zdjęciem', 'slug' => '']);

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
     * @return iterable<string, array{string}>
     */
    public static function badImagesFilters(): iterable
    {
        yield 'a value that is no filter' => ['images=any'];
        yield 'with images' => ['images=some'];
        yield 'capitals' => ['images=NONE'];
        yield 'empty' => ['images='];
        yield 'an array' => ['images[]=none'];
    }

    #[DataProvider('badImagesFilters')]
    public function testAnImagesFilterOtherThanNoneIsRejected(string $query): void
    {
        $this->api('GET', '/api/v1/admin/products?'.$query);

        $problem = $this->assertProblem(400);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertCount(1, $problem['violations']);
        $violation = $problem['violations'][0];
        self::assertIsArray($violation);
        self::assertSame('images', $violation['propertyPath']);
        self::assertSame('Filtr zdjęć może mieć tylko wartość none.', $violation['title']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownSorts(): iterable
    {
        yield 'unknown' => ['sort=zz'];
        yield 'empty' => ['sort='];
        yield 'another letter case' => ['sort=NAME'];
        yield 'an array' => ['sort[]=name'];
        yield 'a keyed array' => ['sort[a]=b'];
    }

    #[DataProvider('unknownSorts')]
    public function testAnUnknownSortIsRefusedWithAPolishMessage(string $query): void
    {
        $this->api('GET', '/api/v1/admin/products?'.$query);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([['propertyPath' => 'sort', 'title' => 'Sortowanie może mieć tylko wartość name, -name, -updatedAt albo updatedAt.']], $this->violations(400));
    }

    public function testTheListSearchesByNameAndFiltersByCategory(): void
    {
        $other = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager)->save($other);
        $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1']);
        $this->createProduct(['name' => 'Bidon obcy', 'slug' => 'bidon-obcy', 'mainCategoryId' => $other->id()->toString()]);
        $this->createProduct(['name' => 'Plecak', 'slug' => 'plecak']);

        $byName = $this->api('GET', '/api/v1/admin/products?q=bidon');
        $byBoth = $this->api('GET', '/api/v1/admin/products?q=bidon&category='.$other->id()->toString().'&status=draft');

        self::assertSame(['Bidon 1', 'Bidon obcy'], array_column(self::list($byName['items']), 'name'));
        self::assertSame(['Bidon obcy'], array_column(self::list($byBoth['items']), 'name'));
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
        $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1', 'code' => 'P-7']);
        $this->createProduct(['name' => 'Kubek p-7', 'slug' => 'kubek', 'code' => 'KUBEK']);
        $this->createProduct(['name' => 'Plecak', 'slug' => 'plecak', 'code' => 'P-77']);
        if ($fallback) {
            ProductListFallback::over(self::getContainer(), FaultingHttpClient::TIMEOUT);
        }

        $body = $this->api('GET', '/api/v1/admin/products?q=p-7');

        self::assertSame(['Bidon 1', 'Kubek p-7'], array_column(self::list($body['items']), 'name'));
        self::assertSame(['P-7', 'KUBEK'], array_column(self::list($body['items']), 'code'));
        self::assertSame(['value' => 2, 'capped' => false], $body['total']);
        self::assertSame($fallback, $body['degraded']);
    }

    #[DataProvider('sources')]
    public function testTheTermFindsAProductTheBackfillHasNotReachedByTheCodeOfItsId(bool $fallback): void
    {
        $view = $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1']);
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
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager)->save($other);
        $this->createProduct(['name' => 'Bidon 1', 'slug' => 'bidon-1']);
        $this->createProduct(['name' => 'Bidon obcy', 'slug' => 'bidon-obcy', 'mainCategoryId' => $other->id()->toString()]);

        $upper = $this->api('GET', '/api/v1/admin/products?category='.strtoupper($other->id()->toString()));

        self::assertSame(['Bidon obcy'], array_column(self::list($upper['items']), 'name'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedQueries(): iterable
    {
        yield 'one character' => ['q=a'];
        yield 'term over 100 characters' => ['q='.str_repeat('a', 101)];
        yield 'unknown status' => ['status=archived'];
        yield 'empty status' => ['status='];
        yield 'zero per page' => ['perPage=0'];
        yield 'per page over 100' => ['perPage=101'];
        yield 'category not a uuid' => ['category=shoes'];
        yield 'malformed cursor' => ['after=garbage!'];
        yield 'cursor of another shape' => ['after=aGVsbG8'];
    }

    #[DataProvider('rejectedQueries')]
    public function testBadParametersAreRejectedWithViolations(string $query): void
    {
        $this->api('GET', '/api/v1/admin/products?'.$query);

        self::assertNotSame([], $this->violations(400));
        self::assertStringNotContainsString('garbage', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The rule of texts (spec api-input-contract, E6): a phrase without a visible character is too short and a
     * forbidden character is refused, each with one violation of `q`.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function phrasesOutsideTheRule(): iterable
    {
        $tooShort = 'Ta wartość jest zbyt krótka. Powinna mieć 2 lub więcej znaków.';
        yield 'three ASCII spaces' => ['%20%20%20', $tooShort];
        yield 'two NBSP' => ['%C2%A0%C2%A0', $tooShort];
        yield 'three U+200B' => ['%E2%80%8B%E2%80%8B%E2%80%8B', $tooShort];
        yield 'three U+3164' => ['%E3%85%A4%E3%85%A4%E3%85%A4', $tooShort];
        yield 'U+009F inside' => ['bi%C2%9Fdon', 'Szukana fraza zawiera niedozwolone znaki.'];
        yield 'U+2028 at the end' => ['bidon%E2%80%A8', 'Szukana fraza zawiera niedozwolone znaki.'];
    }

    #[DataProvider('phrasesOutsideTheRule')]
    public function testAPhraseOutsideTheRuleIsRejected(string $phrase, string $title): void
    {
        $this->createProduct(['name' => 'Bidon', 'slug' => 'bidon']);

        $this->api('GET', '/api/v1/admin/products?q='.$phrase);

        self::assertSame([['propertyPath' => 'q', 'title' => $title]], $this->violations(400));
    }

    public function testThePhraseIsSearchedForWithoutTheWhiteSpaceAndInvisibleCharactersAtItsEnds(): void
    {
        $this->createProduct(['name' => 'Bidon', 'slug' => 'bidon']);
        $this->createProduct(['name' => 'Plecak', 'slug' => 'plecak']);

        $found = $this->api('GET', '/api/v1/admin/products?q=%E2%80%8B%C2%A0bidon%C2%A0%E2%80%8B');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Bidon'], array_column(self::list($found['items']), 'name'));
    }

    public function testAnUnknownCategoryIsNotFound(): void
    {
        $this->api('GET', '/api/v1/admin/products?category='.self::UNKNOWN_ID);

        $this->assertProblem(404);
    }

    public function testTheViewHoldsEverythingTheFormNeeds(): void
    {
        $extra = CategoryFactory::createOne();
        new \App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository($this->entityManager)->save($extra);
        $created = $this->createProduct(['additionalCategoryIds' => [$extra->id()->toString()]]);

        $view = $this->api('GET', '/api/v1/admin/products/'.self::string($created['id']));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertSame($created, $view);
        self::assertSame(1, $view['version']);
        self::assertSame('draft', $view['status']);
        self::assertNull($view['firstPublishedAt']);
        self::assertFalse($view['slugLocked']);
        self::assertSame(['Buty biegowe', 'buty-biegowe', 'Lekkie buty na szlak.'], [$view['name'], $view['slug'], $view['shortDescription']]);
        self::assertSame($this->category->id()->toString(), $view['mainCategoryId']);
        self::assertSame([$extra->id()->toString()], $view['additionalCategoryIds']);
        self::assertSame('standard', $view['taxClass']);
        self::assertSame(['Rozmiar'], $view['variantAxes']);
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

    public function testTheViewOfAPublishedProductIsSlugLocked(): void
    {
        $published = $this->publish($this->createProduct());

        $view = $this->api('GET', '/api/v1/admin/products/'.self::string($published['id']));

        self::assertSame('published', $view['status']);
        self::assertTrue($view['slugLocked']);
        self::assertIsString($view['firstPublishedAt']);
        self::assertSame(2, $view['version']);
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
