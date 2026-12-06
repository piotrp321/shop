<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206120100ValidatePaymentRefundChecks extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Validate the CHECK constraints of the refunds of payment_payment added NOT VALID by Version20261206120000AddPaymentRefundCompletion.';
    }

    public function up(Schema $schema): void
    {
        // A scan of payment_payment under SHARE UPDATE EXCLUSIVE: reads and writes of payments go on (apps/api/CLAUDE.md).
        $this->addSql('ALTER TABLE payment_payment VALIDATE CONSTRAINT payment_payment_refund_required_at_check');
        $this->addSql('ALTER TABLE payment_payment VALIDATE CONSTRAINT payment_payment_refund_completion_check');
    }

    public function down(Schema $schema): void
    {
        // A validated constraint cannot be made NOT VALID again; the down() of the previous migration drops them.
        $this->addSql('SELECT 1');
    }
}
