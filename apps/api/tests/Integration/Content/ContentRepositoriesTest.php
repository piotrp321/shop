<?php

declare(strict_types=1);

namespace App\Tests\Integration\Content;

use App\Content\Domain\Banner;
use App\Content\Domain\BannerContent;
use App\Content\Domain\ContentModifiedConcurrently;
use App\Content\Domain\FeaturedCategories;
use App\Content\Domain\InfoPage;
use App\Content\Domain\InfoPageContent;
use App\Content\Domain\InfoPageSlug;
use App\Content\Infrastructure\Persistence\Doctrine\DoctrineBannerRepository;
use App\Content\Infrastructure\Persistence\Doctrine\DoctrineFeaturedCategoriesRepository;
use App\Content\Infrastructure\Persistence\Doctrine\DoctrineInfoPageRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The repositories of Content on PostgreSQL (rolled back after each test): a write is checked against the stored
 * version, and what is stored is read back as written.
 */
final class ContentRepositoriesTest extends KernelTestCase
{
    private const string KEY = 'originals/1111111111111111111111111111111111111111111111111111111111111111.jpg';
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8100';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8001';

    private EntityManagerInterface $entityManager;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        foreach (['content_banner', 'content_home_section', 'content_featured_category', 'content_page'] as $table) {
            $this->connection->executeStatement('DELETE FROM '.$table);
        }
    }

    public function testABannerIsReadBackAsWrittenWithItsWindowAndVersion(): void
    {
        $repository = new DoctrineBannerRepository($this->entityManager);
        $from = new \DateTimeImmutable('2026-12-01 08:00:00', new \DateTimeZone('UTC'));
        $repository->save(Banner::create(self::ID, $this->content('Szlak', $from), 0, new \DateTimeImmutable('2026-11-30 10:00:00')));
        $this->entityManager->clear();

        $banner = $repository->find(self::ID);

        self::assertNotNull($banner);
        self::assertSame(['Szlak', 1, '/turystyka'], [$banner->content()->title, $banner->version(), $banner->content()->linkPath]);
        self::assertEquals($from, $banner->content()->visibleFrom);
        self::assertNull($banner->content()->visibleUntil);
        self::assertNull($repository->find('not-a-uuid'));
        self::assertNull($repository->find('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8999'));
    }

    public function testASecondWriterWithTheOldVersionIsRefused(): void
    {
        $repository = new DoctrineBannerRepository($this->entityManager);
        $repository->save(Banner::create(self::ID, $this->content('Szlak'), 0, new \DateTimeImmutable()));
        $this->entityManager->clear();

        $first = $repository->find(self::ID);
        self::assertNotNull($first);
        $stale = $repository->find(self::ID);
        self::assertNotNull($stale);
        $first->revise($this->content('Pierwszy'), new \DateTimeImmutable());
        $repository->save($first);
        $stale->revise($this->content('Spóźniony'), new \DateTimeImmutable());

        try {
            $repository->save($stale);
            self::fail('The stale write must be refused.');
        } catch (ContentModifiedConcurrently) {
        }
        self::assertSame(['Pierwszy', 2], array_values($this->connection->fetchAssociative('SELECT title, version FROM content_banner WHERE id = ?', [self::ID]) ?: []));
    }

    public function testABannerReadBeforeARevisionCannotBeDeleted(): void
    {
        $repository = new DoctrineBannerRepository($this->entityManager);
        $repository->save(Banner::create(self::ID, $this->content('Szlak'), 0, new \DateTimeImmutable()));
        $this->entityManager->clear();
        $stale = $repository->find(self::ID);
        $fresh = $repository->find(self::ID);
        self::assertNotNull($stale);
        self::assertNotNull($fresh);
        $fresh->revise($this->content('Nowy'), new \DateTimeImmutable());
        $repository->save($fresh);

        try {
            $repository->delete($stale);
            self::fail('The stale deletion must be refused.');
        } catch (ContentModifiedConcurrently) {
        }
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));

        $repository->delete($repository->find(self::ID) ?? self::fail('The banner is stored.'));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM content_banner'));
    }

    public function testTheFirstFeaturedListIsVersionOneAndAStaleOneIsRefused(): void
    {
        $repository = new DoctrineFeaturedCategoriesRepository($this->entityManager);
        $empty = $repository->get();
        self::assertSame([[], 0], [$empty->categoryIds(), $empty->version()]);
        $empty->replace([self::CATEGORY]);
        $repository->save($empty);
        $this->entityManager->clear();

        $stored = $repository->get();
        self::assertSame([[self::CATEGORY], 1], [$stored->categoryIds(), $stored->version()]);

        // A second writer that read the list before the first one wrote it.
        $this->entityManager->clear();
        $stale = FeaturedCategories::none();
        $stale->replace([]);
        $this->expectException(ContentModifiedConcurrently::class);
        $repository->save($stale);
    }

    public function testAnInformationPageIsReadBackWithItsSectionsAndRevisedAtItsVersion(): void
    {
        $repository = new DoctrineInfoPageRepository($this->entityManager);
        self::assertNull($repository->find(InfoPageSlug::Contact));
        $repository->save(InfoPage::create(InfoPageSlug::Contact, InfoPageContent::of('Kontakt', 'Zapowiedź', [['heading' => 'Adres', 'body' => "Akapit\n\nDrugi"]]), new \DateTimeImmutable()));
        $this->entityManager->clear();

        $page = $repository->find(InfoPageSlug::Contact);

        self::assertNotNull($page);
        self::assertSame(1, $page->version());
        self::assertSame("Akapit\n\nDrugi", $page->content()->sections[0]->body);
        self::assertCount(1, $repository->all());
    }

    private function content(string $title, ?\DateTimeImmutable $from = null): BannerContent
    {
        return BannerContent::of(1, self::KEY, 'Alt', null, $title, null, '/turystyka', 'Zobacz', true, $from, null);
    }
}
