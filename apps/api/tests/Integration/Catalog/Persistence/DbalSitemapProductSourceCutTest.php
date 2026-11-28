<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\Application\Query\SitemapChunkKey;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalSitemapProductSource;
use App\Tests\Support\RecordingConnection;
use App\Tests\Unit\Ordering\SpyLogger;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The guarantees of the cut of the sitemap chunks (docs/features/admin-queries/spec.md, G1 and G2), on rows that are
 * committed (the test connections are outside the DAMA transaction of the kernel; the rows are deleted after the test),
 * so that other connections change the data before and after the cut.
 *
 * The cut is one statement, and a statement sees one state of the data whatever other connections commit while it
 * runs, so G2 needs no transaction; that it is one statement is a test of its own. A change that lands inside the
 * statement cannot be placed by a test, so the changes here land right before and right after it.
 */
final class DbalSitemapProductSourceCutTest extends KernelTestCase
{
    private Connection $control;
    private RecordingConnection $cutting;
    private string $category;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->cutting = DriverManager::getConnection(['wrapperClass' => RecordingConnection::class] + $params, new DbalConfiguration());

        self::assertSame(0, $this->control->fetchOne('SELECT count(*) FROM catalog_product'), 'The test needs a catalogue without committed products.');
        $this->category = Uuid::v7()->toRfc4122();
        $this->control->executeStatement('INSERT INTO catalog_category (id, name, slug, path) VALUES (?, ?, ?, ?)', [$this->category, 'Mapa strony', 'mapa-strony-'.substr($this->category, -12), '/'.$this->category.'/']);
    }

    protected function tearDown(): void
    {
        $this->control->executeStatement('DELETE FROM catalog_product WHERE primary_category_id = ?', [$this->category]);
        $this->control->executeStatement('DELETE FROM catalog_category WHERE id = ?', [$this->category]);
        $this->control->close();
        $this->cutting->close();
        parent::tearDown();
    }

    public function testTheBoundariesAreTheIdsAtPositionsAfterEveryChunkSizeAndTheCutCountsTheProducts(): void
    {
        $this->insert(10, 20, 30, 40, 50, 60, 70, 80, 90, 100);

        $cut = $this->source(10)->boundaries(3);

        // Positions 4, 7 and 10 of the ten products.
        self::assertEquals(new SitemapBoundaries([self::id(40), self::id(70), self::id(100)], 10), $cut);
    }

    public function testTheCutIsOneStatementWithoutATransactionOfItsOwn(): void
    {
        $this->insert(1, 2, 3, 4, 5, 6, 7);

        $this->source(10)->boundaries(3);

        self::assertCount(1, $this->cutting->queries, 'One statement reads one state of the data.');
        self::assertSame([], $this->cutting->transactionEvents);
        self::assertSame('read committed', $this->cutting->fetchOne('SHOW transaction_isolation'));
    }

    public function testACutInsideATransactionOfTheCallerJoinsItWithoutChangingIt(): void
    {
        $this->insert(1, 2, 3, 4, 5, 6, 7);
        $this->cutting->beginTransaction();

        try {
            $boundaries = $this->source(10)->boundaries(3)->ids;

            self::assertSame([self::id(4), self::id(7)], $boundaries);
            self::assertTrue($this->cutting->isTransactionActive(), 'The transaction of the caller stays open.');
        } finally {
            $this->cutting->rollBack();
        }
    }

    public function testEveryProductOfTheStateOfTheCutIsInExactlyOneChunkAndANewProductBelongsToOneToo(): void
    {
        $this->insert(10, 20, 30, 40, 50, 60, 70, 80, 90, 100);
        $snapshot = $this->committedIds();

        $keys = $this->chunkKeys($this->source(4), 3);
        // After the cut: products below, inside and above the boundaries are inserted, and some of the cut are deleted,
        // among them the product of a boundary.
        $this->insert(5, 41, 42, 71, 101);
        $this->delete(20, 50, 70);

        $this->assertEveryIdInOneChunkOfAtMost($snapshot, $keys, 4);
        $this->assertEveryIdInOneChunkOfAtMost($this->committedIds(), $keys, null);
        // The boundary 70 is gone and is still a boundary: the chunks are ranges of values, not lists of rows.
        self::assertSame(self::id(70), $keys[2]->from);
    }

    public function testProductsInsertedAndDeletedBeforeTheCutAreTheStateItReads(): void
    {
        $this->insert(10, 20, 30, 40, 50, 60, 70, 80, 90, 100);
        $this->insert(5, 41, 42, 71, 101);
        $this->delete(20, 50);

        $snapshot = $this->committedIds();
        $keys = $this->chunkKeys($this->source(4), 3);

        self::assertCount(13, $snapshot);
        $this->assertEveryIdInOneChunkOfAtMost($snapshot, $keys, 4);
    }

    public function testBoundariesAreExactWhenTheStatisticsOfTheTableNoLongerDescribeIt(): void
    {
        // The statistics are taken while the table has ten products, then forty come that they know nothing about.
        $this->insert(1, 2, 3, 4, 5, 6, 7, 8, 9, 10);
        $this->control->executeStatement('ANALYZE catalog_product');
        $this->control->executeStatement(
            "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, variant_axes, primary_category_id, version, status, updated_at)
             SELECT ('00000000-0000-4000-8000-' || lpad((1000 + n)::text, 12, '0'))::uuid, 'masowy-'||n, 'Produkt', '', 'standard', '[]'::jsonb, '[]'::jsonb, CAST(? AS uuid), 1, 'published', now()
             FROM generate_series(1, 40) AS n",
            [$this->category],
        );
        $snapshot = $this->committedIds();
        self::assertCount(50, $snapshot);

        $keys = $this->chunkKeys($this->source(5), 5);

        self::assertCount(10, $keys);
        $this->assertEveryIdInOneChunkOfAtMost($snapshot, $keys, 5);
        self::assertSame(50, $this->source(5)->boundaries(5)->productCount);
    }

    public function testAChunkSizeAboveTheRowLimitIsCutByTheRowLimit(): void
    {
        $this->insert(1, 2, 3, 4, 5, 6, 7, 8, 9, 10);

        $cut = $this->source(4)->boundaries(6);

        self::assertSame([self::id(5), self::id(9)], $cut->ids);
    }

    public function testThereAreNoBoundariesWithoutProductsOrWithAtMostAChunkOfThem(): void
    {
        self::assertEquals(new SitemapBoundaries([], 0), $this->source(10)->boundaries(3));

        $this->insert(1, 2, 3);

        self::assertEquals(new SitemapBoundaries([], 3), $this->source(10)->boundaries(3));
    }

    public function testTheProductAtTheLastPositionOfAChunkIsNotItsBoundary(): void
    {
        // Six products in chunks of three: the boundary is the fourth, the sixth only closes the last chunk.
        $this->insert(1, 2, 3, 4, 5, 6);

        self::assertEquals(new SitemapBoundaries([self::id(4)], 6), $this->source(10)->boundaries(3));
    }

    public function testAFailureOfTheStatementReachesTheCaller(): void
    {
        $this->insert(1, 2, 3, 4, 5, 6, 7);
        $this->cutting->beforeQuery = static function (): never {
            throw new \RuntimeException('The connection broke.');
        };

        $this->expectExceptionMessage('The connection broke.');

        $this->source(10)->boundaries(3);
    }

    /**
     * The chunks of a cut: chunk i runs from boundary i - 1 to boundary i, the first and the last with an open end.
     *
     * @return list<SitemapChunkKey>
     */
    private function chunkKeys(DbalSitemapProductSource $source, int $chunkSize): array
    {
        $ids = $source->boundaries($chunkSize)->ids;
        $starts = [null, ...$ids];
        $ends = [...$ids, null];

        return array_map(static fn (?string $start, ?string $end): SitemapChunkKey => SitemapChunkKey::between($start, $end), $starts, $ends);
    }

    /**
     * @param list<string>          $ids   the ids of the state the cut read
     * @param list<SitemapChunkKey> $keys
     */
    private function assertEveryIdInOneChunkOfAtMost(array $ids, array $keys, ?int $limit): void
    {
        self::assertNull($keys[0]->from, 'The first chunk has no start.');
        self::assertNull($keys[\count($keys) - 1]->to, 'The last chunk has no end.');
        $perChunk = array_fill(0, \count($keys), 0);
        foreach ($ids as $id) {
            $containing = [];
            foreach ($keys as $index => $key) {
                if ((null === $key->from || $id >= $key->from) && (null === $key->to || $id < $key->to)) {
                    $containing[] = $index;
                }
            }
            self::assertCount(1, $containing, 'Product '.$id.' is in chunks '.implode(', ', $containing));
            ++$perChunk[$containing[0]];
        }
        if (null === $limit) {
            return;
        }
        foreach ($perChunk as $index => $count) {
            self::assertLessThanOrEqual($limit, $count, 'Chunk '.$index.' has '.$count.' products.');
        }
    }

    private function source(int $rowLimit): DbalSitemapProductSource
    {
        return new DbalSitemapProductSource($this->cutting, $rowLimit, new SpyLogger());
    }

    private function insert(int ...$numbers): void
    {
        foreach ($numbers as $number) {
            $this->control->executeStatement(
                "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, variant_axes, primary_category_id, version, status, updated_at) VALUES (?, ?, 'Produkt', '', 'standard', '[]', '[]', ?, 1, 'published', now())",
                [self::id($number), 'produkt-'.$number, $this->category],
            );
        }
    }

    private function delete(int ...$numbers): void
    {
        foreach ($numbers as $number) {
            $this->control->executeStatement('DELETE FROM catalog_product WHERE id = ?', [self::id($number)]);
        }
    }

    /**
     * @return list<string>
     */
    private function committedIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->control->fetchFirstColumn('SELECT id FROM catalog_product ORDER BY id');

        return $ids;
    }

    private static function id(int $number): string
    {
        return \sprintf('00000000-0000-4000-8000-%012d', $number);
    }
}
