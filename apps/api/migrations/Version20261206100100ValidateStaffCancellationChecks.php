<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100100ValidateStaffCancellationChecks extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Validate the CHECK constraints of ordering_order added NOT VALID by Version20261206100000CancelUnpaidOrdersByStaff.';
    }

    public function up(Schema $schema): void
    {
        // A scan of ordering_order under SHARE UPDATE EXCLUSIVE: reads and writes of orders go on (apps/api/CLAUDE.md).
        $this->addSql('ALTER TABLE ordering_order VALIDATE CONSTRAINT ordering_order_paid_check');
        $this->addSql('ALTER TABLE ordering_order VALIDATE CONSTRAINT ordering_order_refund_check');
    }

    public function down(Schema $schema): void
    {
        // A validated constraint cannot be made NOT VALID again; the down() of the previous migration restores the old
        // constraints.
        $this->addSql('SELECT 1');
    }
}
