<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The partial indexes of the two queues of refunds of payments in the panel: the pending ones by the moment they were
 * marked, the completed ones by the moment of the completion (both with the id that breaks ties of the keyset).
 *
 * Built CONCURRENTLY, so payments go on while the table is indexed. That cannot run in a transaction, so the migration
 * is not transactional and every statement commits on its own. A build that failed (or whose Job was stopped) leaves
 * an INVALID index of its name, which IF NOT EXISTS would keep for good: that one is dropped first, so a retried Job
 * `migrate` builds it anew. A valid index is left as it is.
 */
final class Version20261206120200IndexPaymentRefunds extends AbstractMigration
{
    private const array INDEXES = [
        'payment_payment_refund_pending_idx' => '(refund_required_at, id) WHERE refund_required_reason IS NOT NULL AND refund_completed_at IS NULL',
        'payment_payment_refund_completed_idx' => '(refund_completed_at, id) WHERE refund_completed_at IS NOT NULL',
    ];

    public function getDescription(): string
    {
        return 'Partial indexes of the pending and completed refunds of payment_payment, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $name => $definition) {
            if ($this->isInvalid($name)) {
                $this->addSql("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
            }
            $this->addSql("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON payment_payment {$definition}");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            $this->addSql("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }

    private function isInvalid(string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [$name],
        );
    }
}
