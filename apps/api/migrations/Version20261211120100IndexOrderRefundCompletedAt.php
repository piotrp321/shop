<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The index of the orders by the completion of the refund of a cancellation, of those completed only:
 * ordering:read-models:rebuild finds the next hour with a refund and sums the refunds of one hour on it.
 *
 * Built CONCURRENTLY like Version20261115160100IndexOrderPaidAt: not transactional, and an INVALID index of the name
 * left by a failed build is dropped first, so a retried Job `migrate` builds it anew.
 */
final class Version20261211120100IndexOrderRefundCompletedAt extends AbstractMigration
{
    private const string NAME = 'ordering_order_refund_completed_at_idx';

    public function getDescription(): string
    {
        return 'Partial index by refund_completed_at of ordering_order, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [self::NAME],
        )) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME.' ON ordering_order (refund_completed_at) WHERE refund_completed_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
    }
}
