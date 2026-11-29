<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalSitemapCuts;
use App\Tests\Support\StatementCounter;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The published versions of the sitemap cut (table `catalog_sitemap_cut`): one row per chunk size, written by one
 * statement, so a reader sees the version before or the version after and a failed write leaves the one before. The
 * rows are committed on connections outside the DAMA transaction of the kernel and deleted after each test.
 */
final class DbalSitemapCutsTest extends KernelTestCase
{
    private const string ID_A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a01';
    private const string ID_B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a02';
    private const string ID_C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a03';

    private Connection $writer;
    private Connection $reader;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->writer = DriverManager::getConnection($params, new DbalConfiguration());
        $this->reader = DriverManager::getConnection($params, new DbalConfiguration());
        self::assertSame(0, $this->reader->fetchOne('SELECT count(*) FROM catalog_sitemap_cut'), 'The test needs a table without committed versions.');
    }

    protected function tearDown(): void
    {
        $this->reader->executeStatement('DELETE FROM catalog_sitemap_cut');
        $this->writer->close();
        $this->reader->close();
        parent::tearDown();
    }

    public function testNothingIsPublishedBeforeTheFirstCut(): void
    {
        self::assertNull(new DbalSitemapCuts($this->reader)->published(10000));
    }

    public function testAPublishedVersionIsReadBackWithEveryField(): void
    {
        $cutAt = new \DateTimeImmutable('2026-11-28T12:34:56.789012+01:00');

        new DbalSitemapCuts($this->writer)->publish(10000, new SitemapBoundaries([self::ID_A, self::ID_B], 25000), $cutAt);

        $version = new DbalSitemapCuts($this->reader)->published(10000);
        self::assertNotNull($version);
        self::assertSame(10000, $version->chunkSize);
        self::assertSame([self::ID_A, self::ID_B], $version->boundaries, 'The boundaries keep their order.');
        self::assertSame(25000, $version->productCount);
        self::assertEquals(new \DateTimeImmutable('2026-11-28T12:34:56+01:00'), $version->cutAt, 'The moment of the cut is kept to the second, rounded down: a version is never taken for newer than it is.');
    }

    public function testAVersionWithoutBoundariesIsReadBackAsAnEmptyList(): void
    {
        new DbalSitemapCuts($this->writer)->publish(10000, new SitemapBoundaries([], 3), new \DateTimeImmutable());

        self::assertSame([], new DbalSitemapCuts($this->reader)->published(10000)?->boundaries);
    }

    public function testANewVersionReplacesTheOldOneOfTheSameChunkSizeAndLeavesTheOthers(): void
    {
        $cuts = new DbalSitemapCuts($this->writer);
        $cuts->publish(10000, new SitemapBoundaries([self::ID_A], 15000), new \DateTimeImmutable('2026-11-28T10:00:00+00:00'));
        $cuts->publish(500, new SitemapBoundaries([self::ID_C], 700), new \DateTimeImmutable('2026-11-28T10:00:00+00:00'));

        $cuts->publish(10000, new SitemapBoundaries([self::ID_B], 16000), new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        $reader = new DbalSitemapCuts($this->reader);
        self::assertSame([self::ID_B], $reader->published(10000)?->boundaries);
        self::assertSame(16000, $reader->published(10000)->productCount);
        self::assertSame([self::ID_C], $reader->published(500)?->boundaries);
        self::assertSame(2, $this->reader->fetchOne('SELECT count(*) FROM catalog_sitemap_cut'));
    }

    public function testAVersionIsWrittenByOneStatement(): void
    {
        // On the connection of the kernel, which StatementCounter counts (the rows go with the DAMA transaction of the test).
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(Connection::class, $kernelConnection);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $statements = $counter->count();
        $writes = $counter->writes();

        new DbalSitemapCuts($kernelConnection)->publish(10000, new SitemapBoundaries([self::ID_A], 15000), new \DateTimeImmutable());

        self::assertSame(1, $counter->count() - $statements, 'A reader sees the version before the write or the whole version after it.');
        self::assertSame(1, $counter->writes() - $writes);
        self::assertSame([self::ID_A], new DbalSitemapCuts($kernelConnection)->published(10000)?->boundaries);
    }

    public function testAFailedWriteLeavesThePreviousVersion(): void
    {
        $cuts = new DbalSitemapCuts($this->writer);
        $cuts->publish(10000, new SitemapBoundaries([self::ID_A], 15000), new \DateTimeImmutable('2026-11-28T10:00:00+00:00'));

        try {
            // NUL cannot be stored in jsonb: PostgreSQL refuses the statement.
            $cuts->publish(10000, new SitemapBoundaries([self::ID_B, "\0"], 99999), new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));
            self::fail('The write has to fail.');
        } catch (\Throwable) {
        }

        $version = new DbalSitemapCuts($this->reader)->published(10000);
        self::assertSame([self::ID_A], $version?->boundaries);
        self::assertSame(15000, $version->productCount);
        self::assertEquals(new \DateTimeImmutable('2026-11-28T10:00:00+00:00'), $version->cutAt);
    }

    public function testAReaderDoesNotSeeAVersionBeforeItIsCommittedAndSeesAllOfItAfterwards(): void
    {
        $cuts = new DbalSitemapCuts($this->writer);
        $cuts->publish(10000, new SitemapBoundaries([self::ID_A], 15000), new \DateTimeImmutable('2026-11-28T10:00:00+00:00'));
        $this->writer->beginTransaction();
        $cuts->publish(10000, new SitemapBoundaries([self::ID_B, self::ID_C], 25000), new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));

        $during = new DbalSitemapCuts($this->reader)->published(10000);
        $this->writer->commit();
        $after = new DbalSitemapCuts($this->reader)->published(10000);

        self::assertSame([self::ID_A], $during?->boundaries);
        self::assertSame(15000, $during->productCount);
        self::assertSame([self::ID_B, self::ID_C], $after?->boundaries);
        self::assertSame(25000, $after->productCount);
    }
}
