<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The filter of the order list by the payment state with either sort: (payment_state, placed_at DESC, id DESC) and
 * (payment_state, total_gross, id), and with a status, newest or oldest first and in the count,
 * (payment_state, status, placed_at DESC, id DESC): without it a status that the state rarely or never has (delivered
 * and refunded) read every order of the state to fill the page (0.6-0.9 s on 10 million orders, 0.03 ms with it). All
 * only of the orders that are not simply paid (about a tenth of them; the paid ones are most of the table, so the
 * indexes of the sorts read them with the condition as a filter).
 *
 * Built CONCURRENTLY like Version20261213140000IndexReviewProductSubmitted: not transactional, and an INVALID index of
 * a name left by a failed build is dropped first, so a retried Job `migrate` builds it anew.
 */
final class Version20261214100100IndexOrderPaymentState extends AbstractMigration
{
    private const array INDEXES = [
        'ordering_order_payment_state_placed_idx' => '(payment_state, placed_at DESC, id DESC)',
        'ordering_order_payment_state_total_idx' => '(payment_state, total_gross, id)',
        'ordering_order_payment_state_status_placed_idx' => '(payment_state, status, placed_at DESC, id DESC)',
    ];

    public function getDescription(): string
    {
        return 'Partial indexes of ordering_order by the payment state, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (true === $this->connection->fetchOne(
                'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                [$name],
            )) {
                $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
            }
            $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.$name.' ON ordering_order '.$columns." WHERE payment_state <> 'paid'");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
        }
    }
}
