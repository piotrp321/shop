<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The filter of the order list by the delivery method: (delivery_method_id, placed_at DESC, id DESC). Without it a rare
 * method (a new one, a few orders) read the whole table for the first page and the count (about 1.6 s on 10 million
 * orders; docs/features/order-management/spec.md, „Indeksy”).
 *
 * Built CONCURRENTLY like Version20261214100100IndexOrderPaymentState: not transactional, and an INVALID index of the
 * name left by a failed build is dropped first, so a retried Job `migrate` builds it anew.
 */
final class Version20261214100200IndexOrderDeliveryMethod extends AbstractMigration
{
    private const string NAME = 'ordering_order_delivery_method_placed_idx';

    public function getDescription(): string
    {
        return 'Index of ordering_order by the delivery method and the placement, built concurrently.';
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
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME.' ON ordering_order (delivery_method_id, placed_at DESC, id DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
    }
}
