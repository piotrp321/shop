<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Concurrency;

use App\Catalog\Infrastructure\Persistence\Doctrine\DbalSitemapProductSource;
use App\Tests\Integration\Ordering\Concurrency\ParallelProcesses;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * G2 of the cut of the sitemap chunks (docs/features/admin-queries/spec.md) with writes that really overlap it: the cut runs in
 * a process of its own (pcntl_fork, ParallelProcesses), on its own connection, 100 000 committed products and chunks of 1000,
 * while another process inserts and deletes products without a pause (every statement commits). This is a test of the behaviour
 * of the cut, not a regression test: the cut was correct before it was written.
 *
 * The overlap is forced and checked, not hoped for: the writer takes a number of a sequence in every insert, the cutter reads
 * the sequence before and after each cut and goes on cutting until three cuts have seen at least ten writes begin while they
 * ran (the cut of 100 000 keys takes tens of milliseconds, a write less than one); the test fails when it did not get them.
 * The writer stops when the cutter is done.
 *
 * What every cut has to satisfy, whatever the writer did meanwhile: the boundaries are strictly increasing; every product that
 * existed through the whole cut (the 100 000 of the setup, which the writer never touches) is in exactly one chunk (ranges
 * with open ends); the chunks of one state of the data have exactly 1000 products, and the writer keeps at most WINDOW + 1
 * products of its own, so a chunk before the last holds between 1000 - (WINDOW + 1) and 1000 of the setup's products, the count
 * of the products is within WINDOW + 1 of 100 000 and it agrees with the number of the boundaries (ceil(count / 1000) - 1: the
 * count and the boundaries are of the same state).
 */
final class SitemapCutConcurrencyTest extends KernelTestCase
{
    private const int STABLE = 100_000;
    private const int CHUNK = 1000;
    private const int WINDOW = 40;
    private const string SEQUENCE = 'catalog_sitemap_test_writes';

    private Connection $control;
    private string $category;

    protected function setUp(): void
    {
        $this->control = self::connection();
        self::assertSame(0, $this->control->fetchOne('SELECT count(*) FROM catalog_product'), 'The test needs a catalogue without committed products.');
        $this->category = Uuid::v7()->toRfc4122();
        $this->control->executeStatement('INSERT INTO catalog_category (id, name, slug, path) VALUES (?, ?, ?, ?)', [$this->category, 'Mapa strony', 'mapa-strony-'.substr($this->category, -12), '/'.$this->category.'/']);
        $this->control->executeStatement('DROP SEQUENCE IF EXISTS '.self::SEQUENCE);
        $this->control->executeStatement('CREATE SEQUENCE '.self::SEQUENCE);
        $this->control->executeStatement(
            "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, variant_axes, primary_category_id, version, status, updated_at)
             SELECT ('00000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid, 'stable-'||n, 'Produkt', '', 'standard', '[]'::jsonb, '[]'::jsonb, CAST(? AS uuid), 1, 'published', now()
             FROM generate_series(1, ?) AS n",
            [$this->category, self::STABLE],
        );
        $this->control->executeStatement('ANALYZE catalog_product');
    }

    protected function tearDown(): void
    {
        $this->control->executeStatement('DELETE FROM catalog_product WHERE primary_category_id = ?', [$this->category]);
        $this->control->executeStatement('DELETE FROM catalog_category WHERE id = ?', [$this->category]);
        $this->control->executeStatement('DROP SEQUENCE IF EXISTS '.self::SEQUENCE);
        $this->control->close();
        parent::tearDown();
    }

    public function testCutsThatRunWhileProductsAreInsertedAndDeletedSeeOneStateOfTheData(): void
    {
        $stop = sys_get_temp_dir().'/sitemap-cut-stop-'.bin2hex(random_bytes(6));
        $category = $this->category;

        [$writerOutcome, $cutterOutcome] = ParallelProcesses::run($this->control, [
            static function () use ($stop, $category): \Closure {
                $connection = self::connection();

                return static fn (): string => self::write($connection, $category, $stop);
            },
            static function () use ($stop): \Closure {
                $connection = self::connection();

                return static fn (): string => self::cut($connection, $stop);
            },
        ]);
        @unlink($stop);

        self::assertStringStartsWith('writes ', $writerOutcome, $writerOutcome);
        $cuts = json_decode($cutterOutcome, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($cuts);
        $overlapping = array_filter($cuts, static fn (mixed $cut): bool => \is_array($cut) && \is_int($cut['writes']) && $cut['writes'] >= 10);
        self::assertGreaterThanOrEqual(3, \count($overlapping), 'The writes did not overlap the cuts: '.$cutterOutcome);
        foreach ($cuts as $cut) {
            self::assertIsArray($cut);
            /** @var array{ids: list<string>, count: int, writes: int} $cut */
            $this->assertOneStateOfTheData($cut['ids'], $cut['count']);
        }
    }

    /**
     * @param list<string> $boundaries
     */
    private function assertOneStateOfTheData(array $boundaries, int $count): void
    {
        $previous = null;
        foreach ($boundaries as $boundary) {
            self::assertTrue(null === $previous || $boundary > $previous, 'The boundaries are strictly increasing.');
            $previous = $boundary;
        }
        self::assertGreaterThanOrEqual(self::STABLE, $count);
        self::assertLessThanOrEqual(self::STABLE + self::WINDOW + 1, $count, 'The count is of one state of the data.');
        self::assertSame(intdiv($count - 1, self::CHUNK), \count($boundaries), 'The boundaries and the count are of the same state.');

        // The chunks are ranges with open ends, so a product is in exactly one of them; count the setup's products in each.
        $perChunk = array_fill(0, \count($boundaries) + 1, 0);
        for ($number = 1; $number <= self::STABLE; ++$number) {
            $id = \sprintf('00000000-0000-4000-8000-%012d', $number);
            $low = 0;
            $high = \count($boundaries);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($boundaries[$middle] <= $id) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            ++$perChunk[$low];
        }
        self::assertSame(self::STABLE, array_sum($perChunk), 'Every product of the setup is in exactly one chunk.');
        foreach ($perChunk as $index => $products) {
            self::assertLessThanOrEqual(self::CHUNK, $products, 'Chunk '.$index);
            if ($index < \count($boundaries)) {
                self::assertGreaterThanOrEqual(self::CHUNK - self::WINDOW - 1, $products, 'Chunk '.$index.' has fewer products than one state of the data can give it.');
            }
        }
    }

    /**
     * The writer: inserts a product (a random id, so every chunk gets some) and deletes the one it inserted WINDOW inserts ago,
     * every statement in its own transaction, until the cutter is done.
     */
    private static function write(Connection $connection, string $category, string $stop): string
    {
        $alive = [];
        $writes = 0;
        $deadline = microtime(true) + 25.0;
        while (!file_exists($stop) && microtime(true) < $deadline) {
            $id = $connection->fetchOne(
                "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, variant_axes, primary_category_id, version, status, updated_at)
                 VALUES (gen_random_uuid(), 'writer-' || nextval('".self::SEQUENCE."'), 'Produkt', '', 'standard', '[]'::jsonb, '[]'::jsonb, CAST(? AS uuid), 1, 'published', now()) RETURNING id",
                [$category],
            );
            \assert(\is_string($id));
            $alive[] = $id;
            ++$writes;
            if (\count($alive) > self::WINDOW) {
                $connection->executeStatement('DELETE FROM catalog_product WHERE id = ?', [array_shift($alive)]);
            }
        }

        return 'writes '.$writes;
    }

    /**
     * The cutter: cuts again and again, noting how many writes began during each cut, until three cuts overlapped the writer.
     */
    private static function cut(Connection $connection, string $stop): string
    {
        $source = new DbalSitemapProductSource($connection, 50_000, new NullLogger());
        $cuts = [];
        $overlapping = 0;
        $deadline = microtime(true) + 20.0;
        while ($overlapping < 3 && \count($cuts) < 40 && microtime(true) < $deadline) {
            $before = self::sequenceValue($connection);
            $cut = $source->boundaries(self::CHUNK);
            $writes = self::sequenceValue($connection) - $before;
            $overlapping += $writes >= 10 ? 1 : 0;
            $cuts[] = ['ids' => $cut->ids, 'count' => $cut->productCount, 'writes' => $writes];
        }
        touch($stop);

        return json_encode($cuts, \JSON_THROW_ON_ERROR);
    }

    private static function sequenceValue(Connection $connection): int
    {
        $value = $connection->fetchOne('SELECT last_value FROM '.self::SEQUENCE);
        \assert(\is_int($value));

        return $value;
    }

    private static function connection(): Connection
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();

        return DriverManager::getConnection($params, new DbalConfiguration());
    }
}
