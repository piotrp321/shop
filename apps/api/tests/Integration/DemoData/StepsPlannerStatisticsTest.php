<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\Sql;
use App\Tests\Support\StatementCounter;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The rows the steps load stay uncommitted in the transaction of the test. A vacuum from another session (autovacuum,
 * after the rollback of an earlier test left dead rows) does not count rows of a transaction in progress: it sets
 * reltuples to 0 while the pages hold the rows of the test. The planner then expects no rows in the tables of the
 * catalog and plans the joins of the reads after the steps (catalog:reindex, the listings) as nested loops over whole
 * tables: in CI each test of GeneratedProductsOnTheRealPathsTest took about a minute instead of a second. The steps of
 * the trait end with ANALYZE in the transaction of the test, which counts its rows and keeps such a vacuum off the
 * tables until the rollback.
 */
final class StepsPlannerStatisticsTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    private Connection $other;

    protected function setUp(): void
    {
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection()->getParams();
        $this->other = DriverManager::getConnection($params, new DbalConfiguration());
    }

    protected function tearDown(): void
    {
        $this->other->close();
        parent::tearDown();
    }

    public function testTheRowEstimatesOfTheCatalogTablesSurviveAVacuumOfAnotherSessionAfterTheCatalogSteps(): void
    {
        $this->catalogSteps();

        // What autovacuum does: it skips a table it cannot lock at once instead of waiting.
        $this->other->executeStatement('VACUUM (SKIP_LOCKED) '.implode(', ', self::CATALOG_TABLES));

        foreach (self::CATALOG_TABLES as $table) {
            $rows = $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table));
            self::assertGreaterThan(0, $rows, $table);
            self::assertGreaterThanOrEqual(intdiv($rows, 2), $this->estimatedRows($table), \sprintf('The planner expects far fewer rows in %s than the %d of the test.', $table, $rows));
        }
    }

    /**
     * A temporary table of a step has no statistics of its columns until ANALYZE: autovacuum never sees it. Without them
     * the planner guesses how selective the joins and groupings over its rows are, and at the millions of rows of a big
     * profile it chose nested loops (docs/features/demo-data/spec.md). So no statement of the steps reads a temporary
     * table before an ANALYZE of it; filling it (INSERT INTO it), a DELETE FROM it that does not join it again (one scan of
     * its own rows, whatever the statistics) and dropping it are not reads. The order of the
     * statements, not a plan: it holds at any size of the data.
     */
    public function testNoStepReadsATemporaryTableBeforeItsAnalyze(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $counter->record();
        try {
            $this->generatedSteps();
            $this->orderSteps();
            $this->verify();
        } finally {
            $statements = $counter->recorded();
        }

        $fresh = [];
        $everyCreated = [];
        $analyzed = [];
        foreach ($statements as $sql) {
            // CREATE TEMP TABLE ... AS SELECT reads the tables of its query.
            $created = 1 === preg_match('/^\s*CREATE\s+TEMP(?:ORARY)?\s+TABLE\s+(\w+)/i', $sql, $match) ? $match[1] : null;
            foreach (array_keys($fresh) as $table) {
                if ($table === $created) {
                    continue;
                }
                $mentions = preg_match_all('/\b'.$table.'\b/', $sql);
                if (0 === $mentions) {
                    continue;
                }
                if (1 === preg_match('/^\s*ANALYZE\b/i', $sql)) {
                    unset($fresh[$table]);
                    $analyzed[$table] = true;
                } elseif (1 === preg_match('/^\s*DROP\s+TABLE\b/i', $sql)) {
                    unset($fresh[$table]);
                } elseif (null !== $created || 1 !== $mentions || 1 !== preg_match('/^\s*(?:INSERT\s+INTO|DELETE\s+FROM)\s+'.$table.'\b/i', $sql)) {
                    self::fail(\sprintf("The temporary table %s is read before an ANALYZE of it:\n%s", $table, $sql));
                }
            }
            if (null !== $created) {
                $fresh[$created] = true;
                $everyCreated[$created] = true;
            }
        }
        // Every temporary table of the steps is analyzed: each one is read after it is filled.
        self::assertSame([], array_keys(array_diff_key($everyCreated, $analyzed)), 'Temporary tables without an ANALYZE.');
        self::assertArrayHasKey('demo_stock_line', $analyzed, 'The steps create the temporary tables of the stock step.');
    }

    private function estimatedRows(string $table): int
    {
        $plan = json_decode(Sql::string($this->connection()->fetchOne('EXPLAIN (FORMAT JSON) SELECT * FROM '.$table)), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);
        self::assertIsArray($plan[0] ?? null);
        self::assertIsArray($plan[0]['Plan'] ?? null);

        return Sql::int($plan[0]['Plan']['Plan Rows'] ?? null);
    }
}
