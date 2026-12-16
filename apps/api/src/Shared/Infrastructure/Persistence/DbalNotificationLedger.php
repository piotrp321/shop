<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence;

use App\Shared\Application\Notification\NotificationClaim;
use App\Shared\Application\Notification\NotificationLedger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

/**
 * The emails of a module in its own table, through DBAL, not through records of the ORM (the record of the table only
 * defines the schema), and never through the row of the subject, so its version stays. The table has the primary key
 * (<subject column>, kind) and the columns claimed_until and sent_at; each module wires one instance with its table
 * (config/services.yaml): ordering_order_notification (order_id), ordering_order_return_notification (return_id),
 * ordering_return_request_notification (request_id), ordering_order_access_link_notification (correction),
 * invoicing_invoice_notification (invoice_id). Every call is one statement that commits on its own, as the handlers
 * run outside a transaction.
 *
 * The claim is one conditional upsert: a concurrent first claim of the same notification waits for the row of the
 * other and then finds it held, instead of a unique violation (which would close the EntityManager shared with the
 * handler). A claim that did not take the row reads why; a row released or expired in between is claimed again.
 * The times have the precision of the columns (whole seconds, the fraction cut off).
 */
final readonly class DbalNotificationLedger implements NotificationLedger
{
    private const int CLAIM_ATTEMPTS = 3;
    private const string IDENTIFIER = '/^[a-z_]+$/';

    public function __construct(
        private Connection $connection,
        private string $table,
        private string $subjectColumn,
    ) {
        // The names come from the configuration, never from input; they are put into the statements as they are.
        if (1 !== preg_match(self::IDENTIFIER, $table) || 1 !== preg_match(self::IDENTIFIER, $subjectColumn)) {
            throw new \InvalidArgumentException('The table and the subject column of a notification ledger are plain identifiers.');
        }
    }

    public function claim(string $subjectId, string $kind, \DateTimeImmutable $now): NotificationClaim
    {
        for ($attempt = 1; $attempt <= self::CLAIM_ATTEMPTS; ++$attempt) {
            $taken = $this->connection->fetchOne(
                "INSERT INTO {$this->table} AS n ({$this->subjectColumn}, kind, claimed_until, sent_at)
                 VALUES (:subject, :kind, :until, NULL)
                 ON CONFLICT ({$this->subjectColumn}, kind) DO UPDATE SET claimed_until = EXCLUDED.claimed_until
                 WHERE n.sent_at IS NULL AND (n.claimed_until IS NULL OR n.claimed_until <= :now)
                 RETURNING 1",
                ['subject' => $subjectId, 'kind' => $kind, 'until' => $now->modify(self::LEASE), 'now' => $now],
                ['until' => Types::DATETIMETZ_IMMUTABLE, 'now' => Types::DATETIMETZ_IMMUTABLE],
            );
            if (false !== $taken) {
                return NotificationClaim::claimed();
            }

            $row = $this->connection->fetchAssociative(
                "SELECT claimed_until, sent_at FROM {$this->table} WHERE {$this->subjectColumn} = :subject AND kind = :kind",
                ['subject' => $subjectId, 'kind' => $kind],
            );
            if (false === $row) {
                continue;
            }
            if (null !== $row['sent_at']) {
                return NotificationClaim::alreadySent();
            }
            $until = $this->toDateTime($row['claimed_until']);
            if (null !== $until && $until > $now) {
                return NotificationClaim::inProgress($until);
            }
            // Released or expired between the two statements: try again.
        }

        // Others keep claiming and releasing it: come back in a moment.
        return NotificationClaim::inProgress($now);
    }

    public function markSent(string $subjectId, string $kind, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            "INSERT INTO {$this->table} AS n ({$this->subjectColumn}, kind, claimed_until, sent_at)
             VALUES (:subject, :kind, NULL, :now)
             ON CONFLICT ({$this->subjectColumn}, kind) DO UPDATE SET sent_at = COALESCE(n.sent_at, EXCLUDED.sent_at), claimed_until = NULL",
            ['subject' => $subjectId, 'kind' => $kind, 'now' => $now],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function release(string $subjectId, string $kind): void
    {
        $this->connection->executeStatement(
            "UPDATE {$this->table} SET claimed_until = NULL WHERE {$this->subjectColumn} = :subject AND kind = :kind AND sent_at IS NULL",
            ['subject' => $subjectId, 'kind' => $kind],
        );
    }

    private function toDateTime(mixed $value): ?\DateTimeImmutable
    {
        $converted = Type::getType(Types::DATETIMETZ_IMMUTABLE)->convertToPHPValue($value, $this->connection->getDatabasePlatform());
        \assert(null === $converted || $converted instanceof \DateTimeImmutable);

        return $converted;
    }
}
