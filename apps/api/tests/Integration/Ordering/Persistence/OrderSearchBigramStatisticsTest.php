<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The state a deployment leaves: the orders and the customers are there and analysed, then the migrations build the
 * bigram indexes (Version20261129100100IndexOrderSearchBigrams, Version20261129100200IndexCustomerSearchBigrams) on
 * expressions whose statistics only an ANALYZE gathers; the automatic one runs only after a tenth of a table has changed.
 * Without them the planner guesses how many rows hold the bigrams of a fragment without a trigram, and on the 5 million
 * orders of the profile server it walked the index of the sort and read the whole table for `---` (7.4 s, 21 ms once
 * analysed; docs/reports/admin-queries-final-2026-11-29.md). The migration after them analyses both tables, so every
 * bigram index has the statistics of its expression.
 *
 * The rows are in temporary tables in place of the tables (pg_temp comes first in the search path, so the unqualified
 * ANALYZE of the migration reaches them), as in OrderSearchPlanTest; the bigram indexes are built after the ANALYZE of
 * the rows, as the migrations built them on the data of a server.
 */
final class OrderSearchBigramStatisticsTest extends KernelTestCase
{
    private const int ROWS = 20_000;
    private const string MIGRATION = 'Version20261129220000AnalyzeOrderingSearchBigrams';

    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        foreach (['ordering_order', 'ordering_customer'] as $table) {
            $this->connection->executeStatement("CREATE TEMP TABLE {$table} (LIKE public.{$table} INCLUDING ALL)");
        }
        $definitions = $this->bigramIndexes();
        self::assertCount(3, $definitions, 'the bigram indexes of the orders and of the email and the name of the customers');
        foreach (array_keys($definitions) as $index) {
            $this->connection->executeStatement('DROP INDEX pg_temp.'.$index);
        }
        $this->fill();
        $this->connection->executeStatement('ANALYZE ordering_order');
        $this->connection->executeStatement('ANALYZE ordering_customer');
        foreach ($definitions as $definition) {
            $this->connection->executeStatement($definition);
        }
    }

    public function testAfterTheMigrationsTheExpressionOfEveryBigramIndexHasStatistics(): void
    {
        $indexes = array_keys($this->bigramIndexes());
        self::assertSame([], $this->indexesWithStatistics($indexes), 'an index built after the ANALYZE of its table has none');

        $file = __DIR__.'/../../../../migrations/'.self::MIGRATION.'.php';
        self::assertFileExists($file);
        require_once $file;
        $class = 'DoctrineMigrations\\'.self::MIGRATION;
        self::assertTrue(class_exists($class), $class);
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }

        self::assertSame($indexes, $this->indexesWithStatistics($indexes));
    }

    /**
     * @return array<string, string> the definition of each bigram index of the temporary tables, by its name, sorted
     */
    private function bigramIndexes(): array
    {
        /** @var array<string, string> $indexes */
        $indexes = $this->connection->fetchAllKeyValue("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname LIKE 'pg_temp%' AND tablename IN ('ordering_order', 'ordering_customer') AND indexdef LIKE '%ordering_text_bigrams%' ORDER BY indexname");

        return $indexes;
    }

    /**
     * @param list<string> $indexes
     *
     * @return list<string> those of the indexes whose expression has the statistics of its elements, sorted
     */
    private function indexesWithStatistics(array $indexes): array
    {
        /** @var list<string> $analysed */
        $analysed = $this->connection->fetchFirstColumn(
            "SELECT tablename FROM pg_stats WHERE schemaname LIKE 'pg_temp%' AND tablename = ANY(CAST(:indexes AS text[])) AND most_common_elems IS NOT NULL ORDER BY tablename",
            ['indexes' => '{'.implode(',', $indexes).'}'],
        );

        return $analysed;
    }

    private function fill(): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_order (
                    id, number, status, owner_type, customer_id, access_token, email, full_name, phone, street, postal_code, city, country, currency,
                    total_net, total_vat, total_gross, idempotency_key, request_fingerprint, placed_at, payment_deadline, paid_at, payment_id, payment_state, version
                )
                SELECT gen_random_uuid(), 'R-'||(100000 + n), 'paid', 'guest', NULL, substr(md5('t'||n)||md5('u'||n), 1, 43),
                       substr(md5('e'||n), 1, 12)||'@'||(ARRAY['gmail.com', 'wp.pl', 'example.com', 'onet.pl', 'o2.pl'])[1 + n % 5],
                       (ARRAY['Anna', 'Jan', 'Piotr', 'Maria'])[1 + n % 4]||' '||substr(md5('n'||n), 1, 3)||(ARRAY['ski', 'wicz', 'czyk'])[1 + n % 3],
                       '+48600100200', 'Długa 1', '00-950', 'Warszawa', 'PL', 'PLN', 1000, 0, 1000,
                       'stats-'||n, repeat('a', 64), timestamptz '2026-01-01 00:00:00+00' + n * interval '5 minutes',
                       timestamptz '2026-01-01 00:30:00+00' + n * interval '5 minutes', timestamptz '2026-01-01 00:05:00+00' + n * interval '5 minutes', gen_random_uuid(), 'paid', 1
                FROM generate_series(1, :rows) AS n
                SQL,
            ['rows' => self::ROWS],
        );
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
                SELECT 'stats-'||n, substr(md5('e'||n), 1, 12)||'@'||(ARRAY['gmail.com', 'wp.pl', 'example.com'])[1 + n % 3],
                       (ARRAY['Anna', 'Jan', 'Piotr', 'Maria'])[1 + n % 4]||' '||substr(md5('n'||n), 1, 3)||'ski',
                       '+48600100200', 1, 0, 1000, timestamptz '2026-01-01 00:00:00+00', timestamptz '2026-01-01 00:00:00+00' + n * interval '5 minutes', gen_random_uuid()
                FROM generate_series(1, :rows) AS n
                SQL,
            ['rows' => self::ROWS],
        );
    }
}
