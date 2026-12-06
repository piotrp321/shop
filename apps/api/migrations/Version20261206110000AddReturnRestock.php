<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206110000AddReturnRestock extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The goods of a returned order put back on the stock (when, who, a note and the pieces of each line) in ordering_order; its CHECK constraint NOT VALID.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order ADD restocked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ordering_order ADD restocked_by_staff_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE ordering_order ADD restocked_by_username VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE ordering_order ADD restock_note VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE ordering_order ADD restock_lines JSONB DEFAULT NULL');
        // NOT VALID: checked for new and changed rows from now on, without scanning the large table under the lock of
        // this migration; Version20261206110100ValidateReturnRestockCheck validates it (apps/api/CLAUDE.md). The
        // moment, the staff member and the lines (a JSON list, empty when nothing was fit for sale) together, only for
        // a returned order; the note only with them.
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_restock_check CHECK ((restocked_at IS NULL AND restocked_by_staff_id IS NULL AND restocked_by_username IS NULL AND restock_lines IS NULL AND restock_note IS NULL) OR (restocked_at IS NOT NULL AND restocked_by_staff_id IS NOT NULL AND restocked_by_username IS NOT NULL AND restock_lines IS NOT NULL AND jsonb_typeof(restock_lines) = 'array' AND status = 'returned')) NOT VALID");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_restock_check');
        $this->addSql('ALTER TABLE ordering_order DROP restocked_at');
        $this->addSql('ALTER TABLE ordering_order DROP restocked_by_staff_id');
        $this->addSql('ALTER TABLE ordering_order DROP restocked_by_username');
        $this->addSql('ALTER TABLE ordering_order DROP restock_note');
        $this->addSql('ALTER TABLE ordering_order DROP restock_lines');
    }
}
