<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use Doctrine\DBAL\Connection;

/**
 * The record of the verification of the orders and the stock: the moment of the last full verification that found no
 * violation (`full`) and the moment up to which the data is verified (`through`: that full verification, then every scoped
 * one that found no violation after it, each from the start of its own check). The scoped check (demo-data:verify
 * --scoped) relies on it: it checks what changed after `through` and, with its own result, extends it. The moments are
 * of the clock of the database, as text in the format of Postgres (never parsed here).
 */
final readonly class VerifiedState
{
    /**
     * The timestamps of the data are set by the application (the movements, the payments, the history of the orders): the
     * scope starts this long before `through`, so a clock a little behind the one of the database loses nothing.
     */
    public const string MARGIN = '5 minutes';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * The clock of the database now (not the start of the transaction).
     */
    public function now(): string
    {
        return $this->text($this->connection->fetchOne('SELECT clock_timestamp()::text'));
    }

    /**
     * @return array{full: string, through: string}|null null when no full verification is recorded
     */
    public function current(): ?array
    {
        $row = $this->connection->fetchNumeric('SELECT full_at::text, through_at::text FROM demo_data_verification');

        return false === $row ? null : ['full' => $this->text($row[0]), 'through' => $this->text($row[1])];
    }

    /**
     * A full verification that started at `$startedAt` found no violation.
     */
    public function full(string $startedAt): void
    {
        $this->connection->executeStatement(
            'INSERT INTO demo_data_verification (id, full_at, through_at) VALUES (1, CAST(:at AS timestamptz), CAST(:at AS timestamptz))
             ON CONFLICT (id) DO UPDATE SET full_at = EXCLUDED.full_at, through_at = EXCLUDED.through_at',
            ['at' => $startedAt],
        );
    }

    /**
     * A scoped verification that started at `$startedAt` found no violation: the data is verified up to then.
     */
    public function scoped(string $startedAt): void
    {
        $this->connection->executeStatement('UPDATE demo_data_verification SET through_at = greatest(through_at, CAST(? AS timestamptz))', [$startedAt]);
    }

    /**
     * The data is not verified: a full verification found a violation, or the data was generated again.
     */
    public function forget(): void
    {
        $this->connection->executeStatement('DELETE FROM demo_data_verification');
    }

    private function text(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \UnexpectedValueException('The database returned no timestamp.');
        }

        return $value;
    }
}
