<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Backoffice\Application\Audit\AuditEntryRetention;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

/**
 * Removes the expired entries by the index (occurred_at, id). Each batch locks its rows with SKIP LOCKED, so a run
 * at the same time takes the next rows instead of waiting for these.
 */
final readonly class DbalAuditEntryRetention implements AuditEntryRetention
{
    public function __construct(private Connection $connection, private ClockInterface $clock)
    {
    }

    public function purgeExpired(int $batchSize): int
    {
        $before = $this->clock->now()->modify(self::PERIOD);
        $removed = 0;
        do {
            $batch = (int) $this->connection->transactional(static fn (Connection $connection): int|string => $connection->executeStatement(
                'DELETE FROM backoffice_audit_entry WHERE id IN (
                     SELECT id FROM backoffice_audit_entry WHERE occurred_at < :before ORDER BY occurred_at, id LIMIT :size FOR UPDATE SKIP LOCKED)',
                ['before' => $before, 'size' => $batchSize],
                ['before' => Types::DATETIMETZ_IMMUTABLE, 'size' => Types::INTEGER],
            ));
            $removed += $batch;
        } while ($batch === $batchSize);

        return $removed;
    }
}
