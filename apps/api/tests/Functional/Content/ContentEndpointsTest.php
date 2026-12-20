<?php

declare(strict_types=1);

namespace App\Tests\Functional\Content;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Infrastructure\Image\FlysystemProductImageStorage;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Support\InMemory\InMemoryProductImageStorage;
use App\Tests\Support\InMemory\SpyStorefrontCache;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The editable content of the store (docs/features/content/spec.md): the panel endpoints of the banners, the home
 * sections, the featured categories and the information pages, and the public reads, on PostgreSQL (shop_test, rolled
 * back after each test). The image storage and Varnish are fakes here.
 */
final class ContentEndpointsTest extends WebTestCase
{
    use GrantsStaffAccess;
    private const string ADMIN = '/api/v1/admin/content';
    private const string KEY = 'originals/1111111111111111111111111111111111111111111111111111111111111111.jpg';
    private const string UNKNOWN = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8000';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8001';
    private const string OTHER_CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8002';

    private KernelBrowser $client;
    private Connection $connection;
    private SpyStorefrontCache $cache;
    private InMemoryProductImageStorage $storage;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // The fakes of the test live in the container, so the kernel is not rebooted between the requests of a test.
        $this->client->disableReboot();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        foreach (['content_banner', 'content_home_section', 'content_featured_category', 'content_page'] as $table) {
            $this->connection->executeStatement('DELETE FROM '.$table);
        }
        $this->storage = new InMemoryProductImageStorage();
        $this->storage->existing = [self::KEY];
        self::getContainer()->set(FlysystemProductImageStorage::class, $this->storage);
        $this->cache = new SpyStorefrontCache();
        self::getContainer()->set(HttpStorefrontCache::class, $this->cache);
    }

    // --- banners ---

    public function testAnAdministratorCreatesABannerAndReadsItBack(): void
    {
        $banner = $this->send('POST', self::ADMIN.'/banners', $this->banner(['title' => "  Szlak\u{A0}", 'visibleFrom' => '2026-12-01T00:00:00Z']));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(self::ADMIN.'/banners/'.$this->idOf($banner), $this->client->getResponse()->headers->get('Location'));
        self::assertSame(
            ['Szlak', 1, self::KEY, '/turystyka', 'Zobacz', true, '2026-12-01T00:00:00Z', null, 1],
            [$banner['title'], $banner['position'], $banner['imageKey'], $banner['linkPath'], $banner['linkLabel'], $banner['active'], $banner['visibleFrom'], $banner['visibleUntil'], $banner['version']],
        );
        self::assertIsArray($banner['image']);
        self::assertSame('Wędrowcy na szlaku', $banner['image']['alt']);
        self::assertStringContainsString('/', json_encode($banner['image']['variants'], \JSON_THROW_ON_ERROR));
        self::assertSame(['tags:home'], $this->cache->calls);

        $read = $this->send('GET', self::ADMIN.'/banners/'.$this->idOf($banner));
        self::assertResponseStatusCodeSame(200);
        self::assertSame($banner, $read);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheListHasTheBannersByPositionWhetherActiveOrNot(): void
    {
        $second = $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 2, 'title' => 'Drugi', 'active' => false]));
        $first = $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 1, 'title' => 'Pierwszy']));

        $list = $this->send('GET', self::ADMIN.'/banners');

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($list['items']);
        self::assertSame([$first['id'], $second['id']], array_column($list['items'], 'id'));
    }

    public function testABannerIsRevisedAtItsVersionAndAStaleVersionIsAConflict(): void
    {
        $banner = $this->send('POST', self::ADMIN.'/banners', $this->banner());
        $this->cache->calls = [];

        $revised = $this->send('PUT', self::ADMIN.'/banners/'.$this->idOf($banner), $this->banner(['title' => 'Nowy tytuł', 'linkPath' => null, 'linkLabel' => null, 'version' => 1]));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Nowy tytuł', null, 2], [$revised['title'], $revised['linkPath'], $revised['version']]);
        self::assertSame(['tags:home'], $this->cache->calls);

        $this->cache->calls = [];
        $this->send('PUT', self::ADMIN.'/banners/'.$this->idOf($banner), $this->banner(['title' => 'Spóźniony', 'version' => 1]));
        $this->assertProblem(409);
        self::assertSame('Nowy tytuł', $this->connection->fetchOne('SELECT title FROM content_banner WHERE id = ?', [$banner['id']]));
        self::assertSame([], $this->cache->calls, 'a refused write does not purge');
    }

    public function testAStaleVersionIsAConflictAndOnlyANewPhotoNeedsTheStorage(): void
    {
        $banner = $this->send('POST', self::ADMIN.'/banners', $this->banner());
        $path = self::ADMIN.'/banners/'.$this->idOf($banner);
        $this->storage->unavailable = true;

        $this->send('PUT', $path, $this->banner(['version' => 5]));
        $this->assertProblem(409);

        $this->send('PUT', $path, $this->banner(['imageKey' => 'originals/'.str_repeat('b', 64).'.jpg', 'version' => 1]));
        $this->assertProblem(503);

        $hidden = $this->send('PUT', $path, $this->banner(['active' => false, 'version' => 1]));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([false, 2], [$hidden['active'], $hidden['version']]);
    }

    public function testAnUnknownBannerIs404ForReadAndRevise(): void
    {
        $this->send('GET', self::ADMIN.'/banners/'.self::UNKNOWN);
        $this->assertProblem(404);
        $this->send('PUT', self::ADMIN.'/banners/'.self::UNKNOWN, $this->banner(['version' => 1]));
        $this->assertProblem(404);
    }

    public function testABannerIsDeletedAtItsVersionPurgesTheHomePageAndFreesAPlace(): void
    {
        $banners = [];
        for ($i = 0; $i < 10; ++$i) {
            $banners[] = $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => $i, 'title' => 'Baner '.$i]));
        }
        $this->send('POST', self::ADMIN.'/banners', $this->banner());
        $this->assertProblem(409);
        $this->cache->calls = [];

        $this->send('DELETE', self::ADMIN.'/banners/'.$this->idOf($banners[3]).'?version=1');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(['tags:home'], $this->cache->calls);
        self::assertSame(9, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
        $this->send('GET', self::ADMIN.'/banners/'.$this->idOf($banners[3]));
        $this->assertProblem(404);
        $this->send('POST', self::ADMIN.'/banners', $this->banner());
        self::assertResponseStatusCodeSame(201);
        $home = $this->send('GET', '/api/v1/content/home', null, null);
        self::assertIsArray($home['banners']);
        self::assertNotContains('Baner 3', array_column($home['banners'], 'title'));
    }

    public function testADeletionWithAStaleOrMissingVersionOrAnUnknownBannerChangesNothing(): void
    {
        $banner = $this->send('POST', self::ADMIN.'/banners', $this->banner());
        $this->send('PUT', self::ADMIN.'/banners/'.$this->idOf($banner), $this->banner(['title' => 'Nowy', 'version' => 1]));
        $this->cache->calls = [];
        $path = self::ADMIN.'/banners/'.$this->idOf($banner);

        $this->send('DELETE', $path.'?version=1');
        $this->assertProblem(409);
        $this->send('DELETE', $path);
        $this->assertProblem(400);
        $this->send('DELETE', $path.'?version[]=2');
        $this->assertProblem(400);
        $this->send('DELETE', self::ADMIN.'/banners/'.self::UNKNOWN.'?version=1');
        $this->assertProblem(404);
        $this->send('DELETE', self::ADMIN.'/banners/not-a-uuid?version=1');
        $this->assertProblem(404);

        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
        self::assertSame([], $this->cache->calls, 'a refused deletion does not purge');
    }

    public function testAFailingVarnishDoesNotUndoADeletion(): void
    {
        $banner = $this->send('POST', self::ADMIN.'/banners', $this->banner());
        $this->cache->failure = new StorefrontCacheFailure('varnish is down');

        $this->send('DELETE', self::ADMIN.'/banners/'.$this->idOf($banner).'?version=1');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidBanners(): iterable
    {
        yield 'a missing title' => [['title' => ' '], 'title'];
        yield 'a long title' => [['title' => str_repeat('a', 81)], 'title'];
        yield 'a control character' => [['text' => "a\u{0}b"], 'text'];
        yield 'a link to another host' => [['linkPath' => 'https://example.com'], 'linkPath'];
        yield 'a protocol relative link' => [['linkPath' => '//example.com'], 'linkPath'];
        yield 'a link without a label' => [['linkLabel' => null], 'linkLabel'];
        yield 'an image that is not stored' => [['imageKey' => 'originals/2222222222222222222222222222222222222222222222222222222222222222.jpg'], 'imageKey'];
        yield 'a malformed image key' => [['imageKey' => '../x'], 'imageKey'];
        yield 'an end before the start' => [['visibleFrom' => '2026-12-12T00:00:00Z', 'visibleUntil' => '2026-12-11T00:00:00Z'], 'visibleUntil'];
        yield 'a date in a wrong format' => [['visibleFrom' => 'jutro'], 'visibleFrom'];
        yield 'a position out of range' => [['position' => 1000], 'position'];
        yield 'a position that is a text' => [['position' => '1'], 'position'];
        yield 'active that is a text' => [['active' => 'tak'], 'active'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('invalidBanners')]
    public function testAnInvalidBannerIsRefusedAtItsFieldAndNothingIsStored(array $change, string $field): void
    {
        $this->send('POST', self::ADMIN.'/banners', $this->banner($change));

        $this->assertViolationAt($field);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
        self::assertSame([], $this->cache->calls);
    }

    public function testABodyWithoutAKeyOrNotJsonIs4xx(): void
    {
        $body = $this->banner();
        unset($body['active']);
        $this->send('POST', self::ADMIN.'/banners', $body);
        $this->assertViolationAt('active');

        $this->request('POST', self::ADMIN.'/banners', '{"garbage"', TestTokenFactory::staff(['admin']));
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
    }

    public function testTheElevenBannerIsAConflict(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => $i]));
            self::assertResponseStatusCodeSame(201);
        }

        $this->send('POST', self::ADMIN.'/banners', $this->banner());

        $this->assertProblem(409);
        self::assertSame(10, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
    }

    public function testAnUnavailableImageStorageIs503(): void
    {
        $this->storage->unavailable = true;

        $this->send('POST', self::ADMIN.'/banners', $this->banner());

        $this->assertProblem(503);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
    }

    public function testAFailingVarnishDoesNotUndoTheWrite(): void
    {
        $this->cache->failure = new StorefrontCacheFailure('varnish is down');

        $banner = $this->send('POST', self::ADMIN.'/banners', $this->banner());

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM content_banner WHERE id = ?', [$banner['id']]));
    }

    // --- sections ---

    public function testASectionIsCreatedRevisedAndListed(): void
    {
        $this->category(self::CATEGORY, 'turystyka');
        $new = $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => 2, 'active' => true]);
        self::assertResponseStatusCodeSame(201);
        $byCategory = $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'category', 'title' => 'Na biwak', 'categoryId' => self::CATEGORY, 'position' => 1, 'active' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['tags:home', 'tags:home'], $this->cache->calls);

        $list = $this->send('GET', self::ADMIN.'/home-sections');
        self::assertIsArray($list['items']);
        self::assertSame([$byCategory['id'], $new['id']], array_column($list['items'], 'id'));

        $revised = $this->send('PUT', self::ADMIN.'/home-sections/'.$this->idOf($new), ['kind' => 'promotions', 'title' => 'Promocje', 'categoryId' => null, 'position' => 2, 'active' => false, 'version' => 1]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['promotions', false, 2], [$revised['kind'], $revised['active'], $revised['version']]);

        $this->send('PUT', self::ADMIN.'/home-sections/'.$this->idOf($new), ['kind' => 'new', 'title' => 'X', 'categoryId' => null, 'position' => 2, 'active' => true, 'version' => 1]);
        $this->assertProblem(409);
        $read = $this->send('GET', self::ADMIN.'/home-sections/'.$this->idOf($new));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Promocje', 2], [$read['title'], $read['version']]);
        $this->send('GET', self::ADMIN.'/home-sections/'.self::UNKNOWN);
        $this->assertProblem(404);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidSections(): iterable
    {
        yield 'a category section without a category' => [['kind' => 'category', 'categoryId' => null], 'categoryId'];
        yield 'a section of new products with a category' => [['kind' => 'new', 'categoryId' => self::CATEGORY], 'categoryId'];
        yield 'a category that does not exist' => [['kind' => 'category', 'categoryId' => self::UNKNOWN], 'categoryId'];
        yield 'an unknown kind' => [['kind' => 'bestsellers'], 'kind'];
        yield 'an empty title' => [['title' => ''], 'title'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('invalidSections')]
    public function testAnInvalidSectionIsRefusedAtItsField(array $change, string $field): void
    {
        $this->category(self::CATEGORY, 'turystyka');

        $this->send('POST', self::ADMIN.'/home-sections', $change + ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => 1, 'active' => true]);

        $this->assertViolationAt($field);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_home_section'));
    }

    public function testTheNinthSectionIsAConflict(): void
    {
        for ($i = 0; $i < 8; ++$i) {
            $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => $i, 'active' => true]);
            self::assertResponseStatusCodeSame(201);
        }

        $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => 9, 'active' => true]);

        $this->assertProblem(409);
    }

    public function testASectionIsDeletedAtItsVersionAndTheHomePageLosesIt(): void
    {
        $keep = $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'new', 'title' => 'Zostaje', 'categoryId' => null, 'position' => 1, 'active' => true]);
        $gone = $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'promotions', 'title' => 'Znika', 'categoryId' => null, 'position' => 2, 'active' => true]);
        $path = self::ADMIN.'/home-sections/'.$this->idOf($gone);
        $this->cache->calls = [];

        $this->send('DELETE', $path.'?version=2');
        $this->assertProblem(409);
        $this->send('DELETE', $path);
        $this->assertProblem(400);
        $this->send('DELETE', self::ADMIN.'/home-sections/'.self::UNKNOWN.'?version=1');
        $this->assertProblem(404);
        self::assertSame([], $this->cache->calls);

        $this->send('DELETE', $path.'?version=1');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(['tags:home'], $this->cache->calls);
        $home = $this->send('GET', '/api/v1/content/home', null, null);
        self::assertIsArray($home['sections']);
        self::assertSame([$keep['id']], array_column($home['sections'], 'id'));
        $this->send('GET', $path);
        $this->assertProblem(404);
    }

    // --- featured categories ---

    public function testFeaturedCategoriesAreEmptyAtVersionZeroThenReplacedInTheirOrder(): void
    {
        $this->category(self::CATEGORY, 'turystyka');
        $this->category(self::OTHER_CATEGORY, 'rower');

        self::assertSame(['categoryIds' => [], 'version' => 0], $this->send('GET', self::ADMIN.'/featured-categories'));

        $first = $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [self::OTHER_CATEGORY, self::CATEGORY], 'version' => 0]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['categoryIds' => [self::OTHER_CATEGORY, self::CATEGORY], 'version' => 1], $first);
        self::assertSame(['tags:home'], $this->cache->calls);

        $second = $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [self::CATEGORY], 'version' => 1]);
        self::assertSame(['categoryIds' => [self::CATEGORY], 'version' => 2], $second);

        $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [], 'version' => 1]);
        $this->assertProblem(409);
        self::assertSame($second, $this->send('GET', self::ADMIN.'/featured-categories'));
    }

    public function testACategoryIdInUpperCaseIsStoredInLowerCase(): void
    {
        $this->category(self::CATEGORY, 'turystyka');

        $list = $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [strtoupper(self::CATEGORY)], 'version' => 0]);
        self::assertSame([self::CATEGORY], $list['categoryIds']);

        $section = $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'category', 'title' => 'Na biwak', 'categoryId' => strtoupper(self::CATEGORY), 'position' => 1, 'active' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(self::CATEGORY, $section['categoryId']);

        $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [self::CATEGORY, strtoupper(self::CATEGORY)], 'version' => 1]);
        $this->assertViolationAt('categoryIds');
    }

    public function testFeaturedCategoriesRefuseARepeatAndAnUnknownCategory(): void
    {
        $this->category(self::CATEGORY, 'turystyka');

        $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [self::CATEGORY, self::CATEGORY], 'version' => 0]);
        $this->assertViolationAt('categoryIds');

        $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [self::CATEGORY, self::UNKNOWN], 'version' => 0]);
        $this->assertViolationAt('categoryIds[1]');

        $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => ['abc'], 'version' => 0]);
        $this->assertViolationAt('categoryIds');
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_featured_category'));
    }

    // --- information pages ---

    public function testInformationPagesAre404UntilTheyAreSeededThenReadAndRevisedWithoutAPurge(): void
    {
        $this->send('GET', self::ADMIN.'/pages/kontakt');
        $this->assertProblem(404);
        $this->send('GET', '/api/v1/content/pages/kontakt', null, null);
        $this->assertProblem(404);
        $this->storePage('kontakt');

        $page = $this->send('GET', self::ADMIN.'/pages/kontakt');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['kontakt', 'Kontakt', 1], [$page['slug'], $page['title'], $page['version']]);

        $revised = $this->send('PUT', self::ADMIN.'/pages/kontakt', ['title' => 'Napisz do nas', 'lead' => 'Odpowiadamy w dni robocze.', 'sections' => [['heading' => 'Adres', 'body' => "Pierwszy akapit\n\nDrugi akapit"]], 'version' => 1]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Napisz do nas', 2], [$revised['title'], $revised['version']]);
        self::assertSame([], $this->cache->calls, 'an information page is not on the home page');

        $list = $this->send('GET', self::ADMIN.'/pages');
        self::assertIsArray($list['items']);
        self::assertSame(['kontakt'], array_column($list['items'], 'slug'));

        $this->send('PUT', self::ADMIN.'/pages/kontakt', ['title' => 'Stary', 'lead' => '', 'sections' => [], 'version' => 1]);
        $this->assertProblem(409);
        $this->send('PUT', self::ADMIN.'/pages/inna', ['title' => 'X', 'lead' => '', 'sections' => [], 'version' => 1]);
        $this->assertProblem(404);
    }

    public function testAnInformationPageIsRefusedAtTheFieldOfItsSection(): void
    {
        $this->storePage('kontakt');

        $this->send('PUT', self::ADMIN.'/pages/kontakt', ['title' => 'Kontakt', 'lead' => '', 'sections' => [['heading' => 'Ok', 'body' => 'ok'], ['heading' => '', 'body' => 'x']], 'version' => 1]);
        $this->assertViolationAt('sections[1].heading');

        $this->send('PUT', self::ADMIN.'/pages/kontakt', ['title' => 'Kontakt', 'lead' => '', 'sections' => [['heading' => 'Ok', 'body' => "a\u{0}b"]], 'version' => 1]);
        $this->assertViolationAt('sections[0].body');
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM content_page WHERE slug = ?', ['kontakt']));
    }

    // --- access ---

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function rolesWithoutTheRight(): iterable
    {
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE]];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
        yield 'no staff role' => [[]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesWithoutTheRight')]
    public function testOtherStaffAreForbiddenBeforeTheBodyIsRead(array $roles): void
    {
        $this->storePage('kontakt');
        $token = self::staffWithRoles($roles);

        foreach ([
            ['GET', '/banners', null], ['POST', '/banners', '{"garbage"'], ['GET', '/banners/'.self::UNKNOWN, null], ['PUT', '/banners/'.self::UNKNOWN, '{"garbage"'], ['DELETE', '/banners/'.self::UNKNOWN.'?version=1', null], ['DELETE', '/home-sections/'.self::UNKNOWN.'?version=1', null],
            ['GET', '/home-sections', null], ['POST', '/home-sections', '{"garbage"'], ['GET', '/home-sections/'.self::UNKNOWN, null], ['PUT', '/home-sections/'.self::UNKNOWN, '{"garbage"'],
            ['GET', '/featured-categories', null], ['PUT', '/featured-categories', '{"garbage"'],
            ['GET', '/pages', null], ['GET', '/pages/kontakt', null], ['PUT', '/pages/kontakt', '{"garbage"'],
        ] as [$method, $path, $body]) {
            $this->request($method, self::ADMIN.$path, $body, $token);
            $this->assertProblem(403);
        }
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM content_page WHERE slug = ?', ['kontakt']));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function managingRoles(): iterable
    {
        yield 'admin' => [[DefaultStaffRoles::ADMINISTRATOR]];
        yield 'marketing' => [[DefaultStaffRoles::MARKETING]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('managingRoles')]
    public function testAdministratorsAndMarketingManageContent(array $roles): void
    {
        $this->request('POST', self::ADMIN.'/banners', json_encode($this->banner(), \JSON_THROW_ON_ERROR), self::staffWithRoles($roles));

        self::assertResponseStatusCodeSame(201);
    }

    public function testThePanelEndpointsNeedAStaffToken(): void
    {
        $this->request('GET', self::ADMIN.'/banners', null, null);
        $this->assertProblem(401);
        $this->request('GET', self::ADMIN.'/banners', null, TestTokenFactory::customer());
        $this->assertProblem(401);
    }

    // --- public reads ---

    public function testTheHomePageIsPublicAndEmptyWithoutContent(): void
    {
        $this->request('GET', '/api/v1/content/home', null, null);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['banners' => [], 'sections' => [], 'featuredCategoryIds' => []], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testTheHomePageShowsOnlyTheActiveBannersInsideTheirWindowByPosition(): void
    {
        $this->category(self::CATEGORY, 'turystyka');
        $day = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $fmt = static fn (string $modifier): string => $day->modify($modifier)->format('Y-m-d\TH:i:s\Z');
        $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 5, 'title' => 'Drugi']));
        $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 1, 'title' => 'Pierwszy', 'visibleFrom' => $fmt('-1 day'), 'visibleUntil' => $fmt('+1 day')]));
        $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 2, 'title' => 'Wyłączony', 'active' => false]));
        $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 3, 'title' => 'Jeszcze nie', 'visibleFrom' => $fmt('+1 day')]));
        $this->send('POST', self::ADMIN.'/banners', $this->banner(['position' => 4, 'title' => 'Już nie', 'visibleUntil' => $fmt('-1 day')]));
        $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'category', 'title' => 'Na biwak', 'categoryId' => self::CATEGORY, 'position' => 2, 'active' => true]);
        $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => 1, 'active' => true]);
        $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'promotions', 'title' => 'Ukryte', 'categoryId' => null, 'position' => 3, 'active' => false]);
        $this->send('PUT', self::ADMIN.'/featured-categories', ['categoryIds' => [self::CATEGORY], 'version' => 0]);

        $home = $this->send('GET', '/api/v1/content/home', null, null);

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($home['banners']);
        self::assertSame(['Pierwszy', 'Drugi'], array_column($home['banners'], 'title'));
        $first = $home['banners'][0];
        self::assertIsArray($first);
        self::assertSame(['id', 'eyebrow', 'title', 'text', 'linkPath', 'linkLabel', 'image'], array_keys($first));
        self::assertIsArray($first['image']);
        self::assertSame('4:5', $first['image']['aspectRatio']);
        self::assertIsArray($home['sections']);
        self::assertSame(['Nowości', 'Na biwak'], array_column($home['sections'], 'title'));
        self::assertSame([self::CATEGORY], $home['featuredCategoryIds']);
    }

    public function testASectionOfPromotionsCarriesTheTilesOfThePublishedProductsOnPromotionAndTheOthersCarryNone(): void
    {
        $this->category(self::CATEGORY, 'turystyka');
        $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'new', 'title' => 'Nowości', 'categoryId' => null, 'position' => 1, 'active' => true]);
        $this->send('POST', self::ADMIN.'/home-sections', ['kind' => 'promotions', 'title' => 'Promocje', 'categoryId' => null, 'position' => 2, 'active' => true]);
        $this->promotedProduct(1, 'published', '2026-01-01 00:00:00+00', '+1 day');
        $this->promotedProduct(2, 'draft', '2026-01-02 00:00:00+00', '+1 day');
        $this->promotedProduct(3, 'published', '2026-01-03 00:00:00+00', '-1 day');

        $home = $this->send('GET', '/api/v1/content/home', null, null);

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($home['sections']);
        [$new, $promotions] = $home['sections'];
        self::assertIsArray($new);
        self::assertIsArray($promotions);
        self::assertNull($new['products']);
        self::assertIsArray($promotions['products']);
        self::assertCount(1, $promotions['products']);
        $tile = $promotions['products'][0];
        self::assertIsArray($tile);
        self::assertSame(['id', 'publicId', 'name', 'slug', 'shortDescription', 'image', 'rating'], array_keys($tile));
        self::assertSame(['Produkt 1', 'produkt-1', null], [$tile['name'], $tile['slug'], $tile['rating']]);
        self::assertIsArray($tile['image']);
        self::assertSame('listing', $tile['image']['size']);
    }

    public function testAPublicPageIsReadByItsSlugWithoutTheVersion(): void
    {
        $this->storePage('regulamin');

        $page = $this->send('GET', '/api/v1/content/pages/regulamin', null, null);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['slug', 'title', 'lead', 'sections', 'updatedAt'], array_keys($page));
        $this->send('GET', '/api/v1/content/pages/nie-ma', null, null);
        $this->assertProblem(404);
    }

    // --- helpers ---

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function banner(array $change = []): array
    {
        return $change + [
            'position' => 1, 'imageKey' => self::KEY, 'imageAlt' => 'Wędrowcy na szlaku', 'eyebrow' => 'Nowa kolekcja', 'title' => 'Szlak czeka',
            'text' => 'Wszystko na wyprawę', 'linkPath' => '/turystyka', 'linkLabel' => 'Zobacz', 'active' => true, 'visibleFrom' => null, 'visibleUntil' => null,
        ];
    }

    /**
     * @param array<mixed> $resource
     */
    private function idOf(array $resource): string
    {
        self::assertIsString($resource['id']);

        return $resource['id'];
    }

    private function category(string $id, string $slug): Category
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne(['id' => $id, 'name' => ucfirst($slug), 'slug' => $slug]);
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);

        return $category;
    }

    /**
     * A product with one variant in a promotion that starts at $startsAt and ends $endsIn from now (a past modifier: ended).
     */
    private function promotedProduct(int $number, string $status, string $startsAt, string $endsIn): void
    {
        $product = \sprintf('0192f0c4-7c1a-7c4e-9a6e-7b7b00%06d', $number);
        $variant = \sprintf('0192f0c4-7c1a-7c4e-9a6e-5a5a00%06d', $number);
        $promotion = \sprintf('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c%04d', $number);
        $this->connection->executeStatement(
            "INSERT INTO catalog_product (id, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at, public_id)
             OVERRIDING SYSTEM VALUE VALUES (?, ?, ?, 'standard', CAST(? AS jsonb), ?, 1, '[]'::jsonb, ?, now(), ?)",
            [$product, 'Produkt '.$number, 'Opis '.$number, '[{"key": "'.self::KEY.'", "alt": "Zdjęcie"}]', self::CATEGORY, $status, $number],
        );
        $this->connection->executeStatement("INSERT INTO catalog_product_variant (id, product_id, position, option_values) VALUES (?, ?, 0, '[]'::jsonb)", [$variant, $product]);
        $endsAt = new \DateTimeImmutable($endsIn)->format('Y-m-d H:i:sP');
        $this->connection->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, ?, 'catalog', 'percent', 15, false, true, true, true, ?, ?, '2026-01-01 00:00:00+00', '2026-01-01 00:00:00+00', 2)",
            [$promotion, 'Promocja '.$number, $startsAt, $endsAt],
        );
        $this->connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, ?)', [$promotion, $variant]);
    }

    private function storePage(string $slug): void
    {
        $this->connection->insert('content_page', [
            'slug' => $slug, 'title' => 'Kontakt', 'lead' => 'Zapowiedź', 'sections' => '[{"heading":"Adres","body":"ul. Przykładowa 1"}]',
            'updated_at' => '2026-12-01 10:00:00+00', 'version' => 1,
        ]);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = 'staff'): array
    {
        $token = 'staff' === $token ? TestTokenFactory::staff(['admin']) : $token;

        return $this->request($method, $path, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR), $token);
    }

    /**
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?string $body, ?string $token): array
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $path, server: $server, content: $body ?? '');

        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<mixed>
     */
    private function assertProblem(int $status): array
    {
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $problem = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame($status, $problem['status']);
        self::assertStringNotContainsString('garbage', (string) $this->client->getResponse()->getContent());

        return $problem;
    }

    private function assertViolationAt(string $field): void
    {
        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        $paths = array_column($problem['violations'], 'propertyPath');
        self::assertContains($field, $paths, json_encode($problem['violations'], \JSON_UNESCAPED_UNICODE) ?: '');
        foreach ($problem['violations'] as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['title']);
            self::assertDoesNotMatchRegularExpression('/^(This value|The value|This field)/', $violation['title'], 'messages are in Polish');
        }
    }
}
