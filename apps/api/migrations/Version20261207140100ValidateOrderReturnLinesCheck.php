<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207140100ValidateOrderReturnLinesCheck extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Validate the CHECK constraint of the returned pieces of ordering_order added NOT VALID by Version20261207140000AddOrderReturnLines.';
    }

    public function up(Schema $schema): void
    {
        // A scan of ordering_order under SHARE UPDATE EXCLUSIVE: reads and writes of orders go on (apps/api/CLAUDE.md).
        $this->addSql('ALTER TABLE ordering_order VALIDATE CONSTRAINT ordering_order_return_lines_check');
    }

    public function down(Schema $schema): void
    {
        // A validated constraint cannot be made NOT VALID again; the down() of the previous migration drops it.
        $this->addSql('SELECT 1');
    }
}
