<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * The plan the planner chose for the last statement a RecordingConnection recorded, run with EXPLAIN (ANALYZE) as it is
 * (no setting of the planner is changed), and what it did: the rows it read from a table (the rows a scan node returned
 * plus the rows it removed by the filter and the recheck, times the loops) and the indexes its bitmap scans used.
 */
final readonly class AnalyzedPlan
{
    /**
     * @param array<mixed> $root the root node of the plan
     * @param string       $text the statement and its plan as text, for a message
     * @param string       $sql  the statement that was planned
     */
    private function __construct(public array $root, public string $text, public string $sql)
    {
    }

    public static function ofTheLastQuery(RecordingConnection $recording, Connection $database): self
    {
        if ([] === $recording->queries) {
            throw new \LogicException('No query was recorded.');
        }
        [$sql, $params, $types] = $recording->queries[array_key_last($recording->queries)];
        $json = $database->executeQuery('EXPLAIN (ANALYZE, FORMAT JSON) '.$sql, $params, $types)->fetchOne();
        \assert(\is_string($json));
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($decoded) && \is_array($decoded[0] ?? null) && \is_array($decoded[0]['Plan'] ?? null));
        $lines = $database->executeQuery('EXPLAIN (ANALYZE) '.$sql, $params, $types)->fetchFirstColumn();

        return new self($decoded[0]['Plan'], $sql."\n".implode("\n", array_map(static fn (mixed $line): string => \is_string($line) ? $line : '', $lines)), $sql);
    }

    /**
     * The rows the scans of the table (by any method but the bitmap index scan, which reads the index) read.
     */
    public function rowsRead(string $relation): int
    {
        return (int) ceil(self::rowsReadBy($this->root, $relation));
    }

    /**
     * @return list<string> the names of the indexes the bitmap index scans of the plan read
     */
    public function bitmapIndexes(): array
    {
        return self::indexesOf($this->root, 'Bitmap Index Scan');
    }

    /**
     * @return list<string> the names of the indexes that any index scan of the plan read (a bitmap, an index scan, an index only scan)
     */
    public function indexes(): array
    {
        return array_values(array_unique([...self::indexesOf($this->root, 'Bitmap Index Scan'), ...self::indexesOf($this->root, 'Index Scan'), ...self::indexesOf($this->root, 'Index Only Scan')]));
    }

    public function hasSequentialScanOf(string $relation): bool
    {
        return self::sequentialScan($this->root, $relation);
    }

    /**
     * @param array<mixed> $node
     */
    private static function rowsReadBy(array $node, string $relation): float
    {
        $read = 0.0;
        $type = \is_string($node['Node Type'] ?? null) ? $node['Node Type'] : '';
        if ($relation === ($node['Relation Name'] ?? null) && str_contains($type, 'Scan') && !str_contains($type, 'Bitmap Index')) {
            $read += (self::number($node['Actual Rows'] ?? 0) + self::number($node['Rows Removed by Filter'] ?? 0) + self::number($node['Rows Removed by Index Recheck'] ?? 0))
                * self::number($node['Actual Loops'] ?? 1);
        }
        foreach (self::children($node) as $child) {
            $read += self::rowsReadBy($child, $relation);
        }

        return $read;
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<string>
     */
    private static function indexesOf(array $node, string $type): array
    {
        $names = $type === ($node['Node Type'] ?? null) && \is_string($node['Index Name'] ?? null) ? [$node['Index Name']] : [];
        foreach (self::children($node) as $child) {
            array_push($names, ...self::indexesOf($child, $type));
        }

        return $names;
    }

    /**
     * @param array<mixed> $node
     */
    private static function sequentialScan(array $node, string $relation): bool
    {
        if ('Seq Scan' === ($node['Node Type'] ?? null) && $relation === ($node['Relation Name'] ?? null)) {
            return true;
        }
        foreach (self::children($node) as $child) {
            if (self::sequentialScan($child, $relation)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<array<mixed>>
     */
    private static function children(array $node): array
    {
        $children = [];
        $plans = $node['Plans'] ?? [];
        if (\is_array($plans)) {
            foreach ($plans as $child) {
                if (\is_array($child)) {
                    $children[] = $child;
                }
            }
        }

        return $children;
    }

    private static function number(mixed $value): float
    {
        return \is_int($value) || \is_float($value) ? (float) $value : 0.0;
    }
}
