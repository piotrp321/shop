<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The index of the reviews of one product, the latest written first (read backwards): the list of the panel filtered
 * by a product, of any status (docs/features/admin-products/spec.md). The partial index of the published reviews
 * covers only the approved ones.
 *
 * Built CONCURRENTLY like Version20261211120100IndexOrderRefundCompletedAt: not transactional, and an INVALID index
 * of the name left by a failed build is dropped first, so a retried Job `migrate` builds it anew.
 */
final class Version20261213140000IndexReviewProductSubmitted extends AbstractMigration
{
    private const string NAME = 'review_product_review_product_submitted_idx';

    public function getDescription(): string
    {
        return 'Index by product_id, submitted_at, id of review_product_review, built concurrently.';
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
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME.' ON review_product_review (product_id, submitted_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
    }
}
