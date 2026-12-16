<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * ANALYZE of a table of a test of a plan from every row of it, so the statistics the planner chooses by are the same on
 * every run. ANALYZE reads a random sample of 300 × default_statistics_target rows (30 000 by default): on a bigger
 * table the histogram of a column or of an indexed expression differs from run to run, and a rare value that lands in it
 * once in a while makes the planner expect a hundred times more rows of it and choose another plan (#1441: one name of
 * 100 000 in the histogram of lower(full_name), about 1 000 rows expected, and the walk of the index of the sort instead
 * of the trigram indexes). The target is raised for this ANALYZE alone, just enough for the sample to hold the table.
 */
final class PlannerStatistics
{
    /** The rows ANALYZE samples for each unit of the statistics target (PostgreSQL, std_typanalyze). */
    private const int ROWS_PER_TARGET = 300;
    private const int DEFAULT_TARGET = 100;
    private const int MAX_TARGET = 10_000;

    public static function analyze(Connection $connection, string $table): void
    {
        $rows = $connection->fetchOne('SELECT count(*) FROM '.$table);
        \assert(\is_int($rows));
        $target = max(self::DEFAULT_TARGET, intdiv($rows + self::ROWS_PER_TARGET - 1, self::ROWS_PER_TARGET));
        if ($target > self::MAX_TARGET) {
            throw new \LogicException(\sprintf('%s has %d rows, more than ANALYZE can read whole (%d).', $table, $rows, self::MAX_TARGET * self::ROWS_PER_TARGET));
        }

        // A plain SET (not SET LOCAL, which does nothing outside a transaction), undone right after the ANALYZE. A failed
        // ANALYZE aborts the transaction of the test, whose rollback undoes the SET; a RESET there would only hide the
        // error behind "current transaction is aborted".
        $connection->executeStatement('SET default_statistics_target = '.$target);
        $connection->executeStatement('ANALYZE '.$table);
        $connection->executeStatement('RESET default_statistics_target');
    }
}
