<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207140000AddOrderReturnLines extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The pieces of each line that came back with the return of an order (a partial return, F8 of the invoicing) in ordering_order; its CHECK constraint NOT VALID.';
    }

    public function up(Schema $schema): void
    {
        // Null for the returns stored before, which took the whole order back (Order::reconstitute()).
        $this->addSql('ALTER TABLE ordering_order ADD return_lines JSONB DEFAULT NULL');
        // NOT VALID: checked for new and changed rows from now on, without scanning the large table under the lock of
        // this migration; Version20261207140100ValidateOrderReturnLinesCheck validates it (apps/api/CLAUDE.md). A JSON
        // list, only for a returned order.
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_return_lines_check CHECK (return_lines IS NULL OR (returned_at IS NOT NULL AND jsonb_typeof(return_lines) = 'array')) NOT VALID");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_return_lines_check');
        $this->addSql('ALTER TABLE ordering_order DROP return_lines');
    }
}
