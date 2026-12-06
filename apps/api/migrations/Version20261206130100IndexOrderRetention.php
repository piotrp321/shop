<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The candidates of the retention of personal data (ordering:anonymize-expired, docs/features/privacy/spec.md): the
 * real orders that still have their personal data, by (placed_at, id). Partial, so it holds only the orders of
 * visitors of the last 30 days and those waiting for the next run, never the 10 million demo orders that an index of
 * placed_at would walk through. A plain build under the lock of the migration: on the demo server the scan of the table
 * takes seconds, which the demo stage accepts as downtime (apps/api/CLAUDE.md, "Infrastruktura").
 */
final class Version20261206130100IndexOrderRetention extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The partial index of the real orders of ordering_order that still have their personal data, by placed_at and id.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE INDEX ordering_order_retention_idx ON ordering_order (placed_at, id) WHERE NOT demo AND email <> ''");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ordering_order_retention_idx');
    }
}
