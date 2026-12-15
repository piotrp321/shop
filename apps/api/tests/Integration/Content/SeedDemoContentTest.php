<?php

declare(strict_types=1);

namespace App\Tests\Integration\Content;

use App\Catalog\Infrastructure\Image\FlysystemProductImageStorage;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Content\Application\Demo\DemoContentSeeder;
use App\Content\Application\Port\ContentReset;
use App\Content\Application\Port\DemoContentSource;
use App\Content\UI\Console\SeedDemoContentCommand;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Support\InMemory\InMemoryProductImageStorage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * content:seed-demo on shop_test (rolled back after the test): the content of fixtures/content.yaml replaces the stored
 * one, a second run gives the same content, and a missing category or a prod run without --force-reset changes nothing.
 */
final class SeedDemoContentTest extends KernelTestCase
{
    private Connection $connection;
    private InMemoryProductImageStorage $storage;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->storage = new InMemoryProductImageStorage();
        self::getContainer()->set(FlysystemProductImageStorage::class, $this->storage);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->connection->executeStatement('DELETE FROM content_banner');
        $this->connection->executeStatement('DELETE FROM content_page');
    }

    public function testSeedsTheBannersTheSectionsTheFeaturedCategoriesAndThePages(): void
    {
        $this->categories();

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('banners: 5, sections: 4, featured categories: 7, pages: 6', $tester->getDisplay());
        self::assertSame([0, 1, 2, 3, 4], $this->connection->fetchFirstColumn('SELECT position FROM content_banner ORDER BY position'));
        self::assertSame(['new', 'promotions', 'category', 'category'], $this->connection->fetchFirstColumn('SELECT kind FROM content_home_section ORDER BY position'));
        $stored = $this->connection->fetchOne('SELECT category_ids FROM content_featured_category');
        self::assertIsString($stored);
        $featured = json_decode($stored, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($featured);
        self::assertCount(7, $featured);
        self::assertSame(6, $this->connection->fetchOne('SELECT count(*) FROM content_page'));
        self::assertCount(3, array_unique($this->storage->stored), 'every photo is stored once');
    }

    public function testASecondRunReplacesTheContentWithTheSameContent(): void
    {
        $this->categories();
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));

        $second = $this->tester();
        self::assertSame(Command::SUCCESS, $second->execute([]), $second->getDisplay());

        self::assertSame(5, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
        self::assertSame(4, $this->connection->fetchOne('SELECT count(*) FROM content_home_section'));
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM content_featured_category'));
    }

    public function testAMissingCategoryFailsBeforeAnyChange(): void
    {
        $this->connection->insert('content_page', ['slug' => 'kontakt', 'title' => 'Stara', 'lead' => '', 'sections' => '[]', 'updated_at' => '2026-12-01 10:00:00+00', 'version' => 4]);

        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('does not exist', $tester->getDisplay());
        self::assertStringContainsString('Nothing was changed', $tester->getDisplay());
        self::assertSame([['Stara', 4]], array_map(array_values(...), $this->connection->fetchAllAssociative('SELECT title, version FROM content_page')));
    }

    public function testAnUnavailablePhotoStorageFailsBeforeAnyChange(): void
    {
        $this->categories();
        $this->connection->insert('content_page', ['slug' => 'kontakt', 'title' => 'Stara', 'lead' => '', 'sections' => '[]', 'updated_at' => '2026-12-01 10:00:00+00', 'version' => 4]);
        $this->storage->unavailable = true;

        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Nothing was changed', $tester->getDisplay());
        self::assertSame([['Stara', 4]], array_map(array_values(...), $this->connection->fetchAllAssociative('SELECT title, version FROM content_page')));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
    }

    public function testProdWithoutForceResetRefusesAndChangesNothing(): void
    {
        $this->categories();
        $tester = $this->tester('prod');

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('--force-reset', $tester->getDisplay());
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--force-reset' => true]), $tester->getDisplay());
        self::assertSame(5, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
    }

    private function tester(string $environment = 'test'): CommandTester
    {
        $source = self::getContainer()->get(DemoContentSource::class);
        $seeder = self::getContainer()->get(DemoContentSeeder::class);
        $reset = self::getContainer()->get(ContentReset::class);
        self::assertInstanceOf(DemoContentSource::class, $source);
        self::assertInstanceOf(DemoContentSeeder::class, $seeder);
        self::assertInstanceOf(ContentReset::class, $reset);
        $application = new Application();
        $application->addCommand(new SeedDemoContentCommand($source, $seeder, $reset, $environment));

        return new CommandTester($application->find('content:seed-demo'));
    }

    private function categories(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $repository = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $roots = [];
        foreach (['bieganie', 'rower', 'turystyka', 'sporty-zimowe', 'fitness', 'sporty-wodne', 'sporty-druzynowe'] as $slug) {
            $roots[$slug] = CategoryFactory::createOne(['name' => ucfirst($slug), 'slug' => $slug]);
            $repository->save($roots[$slug]);
        }
        $repository->save(CategoryFactory::createOne(['name' => 'Biwak', 'slug' => 'biwak', 'parent' => $roots['turystyka']]));
    }
}
