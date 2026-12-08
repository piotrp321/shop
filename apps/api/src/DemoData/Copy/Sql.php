<?php

declare(strict_types=1);

namespace App\DemoData\Copy;

use App\Ordering\Domain\OrderNumber;

/**
 * The values DBAL returns as mixed, checked and converted to the type the caller expects.
 */
final class Sql
{
    /** An order of the generator (alias `o`): its number index, the number less the first number, is from 0 to below the orders of the profile (`:orders`). */
    public const string GENERATED_ORDER = '(CAST(substr(o.number, 3) AS bigint) - '.OrderNumber::FIRST.' >= 0 AND CAST(substr(o.number, 3) AS bigint) - '.OrderNumber::FIRST.' < :orders)';

    private function __construct()
    {
    }

    public static function int(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_string($value) && 1 === preg_match('/^-?\d+$/D', $value)) {
            return (int) $value;
        }

        throw new \UnexpectedValueException(\sprintf('Expected an integer from the database, got %s.', get_debug_type($value)));
    }

    public static function float(mixed $value): float
    {
        if (\is_int($value) || \is_float($value) || (\is_string($value) && is_numeric($value))) {
            return (float) $value;
        }

        throw new \UnexpectedValueException(\sprintf('Expected a number from the database, got %s.', get_debug_type($value)));
    }

    public static function string(mixed $value): string
    {
        if (\is_string($value)) {
            return $value;
        }

        throw new \UnexpectedValueException(\sprintf('Expected a string from the database, got %s.', get_debug_type($value)));
    }

    /**
     * A PostgreSQL array literal of strings, bound as one parameter and cast on the statement (`?::text[]`, `?::uuid[]`).
     *
     * @param list<string> $values
     */
    public static function textArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"', $values)).'}';
    }

    /**
     * A UUID v7 in SQL: the milliseconds of the moment and 74 bits of the 32 hexadecimal digits of the hash.
     */
    public static function uuidV7(string $moment, string $hash): string
    {
        return \sprintf(
            "CAST(lpad(to_hex(CAST(floor(extract(epoch FROM %1\$s) * 1000) AS bigint)), 12, '0') || '7' || substr(%2\$s, 1, 3) || substr('89ab', get_byte(decode(substr(%2\$s, 4, 2), 'hex'), 0) %% 4 + 1, 1) || substr(%2\$s, 6, 3) || substr(%2\$s, 9, 12) AS uuid)",
            $moment,
            $hash,
        );
    }
}
