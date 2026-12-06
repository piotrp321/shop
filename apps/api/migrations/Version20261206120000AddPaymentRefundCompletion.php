<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206120000AddPaymentRefundCompletion extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The moment a payment was marked for a refund and the completion of the refund (when, who, a note) in payment_payment; their CHECK constraints NOT VALID.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_payment ADD refund_required_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_payment ADD refund_completed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_payment ADD refund_completed_by_staff_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_payment ADD refund_completed_by_username VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment_payment ADD refund_note VARCHAR(500) DEFAULT NULL');
        // A payment is marked for a refund by the webhook that succeeds it, so the moment of its success is the moment
        // of the mark.
        $this->addSql('UPDATE payment_payment SET refund_required_at = COALESCE(completed_at, executed_at, created_at) WHERE refund_required_reason IS NOT NULL');
        // NOT VALID: checked for new and changed rows from now on, without scanning the large table under the lock of
        // this migration; Version20261206120100ValidatePaymentRefundChecks validates them (apps/api/CLAUDE.md). The
        // reason with its moment; a completion only of a marked payment, its moment, staff member and name together,
        // the note only with them.
        $this->addSql('ALTER TABLE payment_payment ADD CONSTRAINT payment_payment_refund_required_at_check CHECK ((refund_required_reason IS NULL) = (refund_required_at IS NULL)) NOT VALID');
        $this->addSql('ALTER TABLE payment_payment ADD CONSTRAINT payment_payment_refund_completion_check CHECK ((refund_completed_at IS NULL OR refund_required_reason IS NOT NULL) AND (refund_completed_at IS NULL) = (refund_completed_by_staff_id IS NULL) AND (refund_completed_at IS NULL) = (refund_completed_by_username IS NULL) AND (refund_note IS NULL OR refund_completed_at IS NOT NULL)) NOT VALID');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment_payment DROP CONSTRAINT payment_payment_refund_completion_check');
        $this->addSql('ALTER TABLE payment_payment DROP CONSTRAINT payment_payment_refund_required_at_check');
        $this->addSql('ALTER TABLE payment_payment DROP refund_required_at');
        $this->addSql('ALTER TABLE payment_payment DROP refund_completed_at');
        $this->addSql('ALTER TABLE payment_payment DROP refund_completed_by_staff_id');
        $this->addSql('ALTER TABLE payment_payment DROP refund_completed_by_username');
        $this->addSql('ALTER TABLE payment_payment DROP refund_note');
    }
}
