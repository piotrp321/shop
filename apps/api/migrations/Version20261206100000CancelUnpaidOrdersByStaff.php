<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100000CancelUnpaidOrdersByStaff extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow staff to cancel an unpaid order: an order cancelled by staff is paid or not, and has a refund exactly when it was paid; the CHECK constraints of ordering_order NOT VALID.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_paid_check');
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_refund_check');
        // NOT VALID: checked for new and changed rows from now on, without scanning the large table under the lock of
        // this migration; Version20261206100100ValidateStaffCancellationChecks validates them (apps/api/CLAUDE.md).
        // Every row valid before is valid now: the rules only allow a cancellation by staff of an unpaid order.
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_paid_check CHECK ((paid_at IS NOT NULL) = (status IN ('paid', 'shipped', 'delivered', 'returned')) OR cancellation_reason IS NOT DISTINCT FROM 'staff') NOT VALID");
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_refund_check CHECK ((refund_amount IS NULL) = (refund_due_at IS NULL) AND (refund_amount IS NOT NULL) = (status = 'returned' OR (cancellation_reason IS NOT DISTINCT FROM 'staff' AND paid_at IS NOT NULL)) AND (refund_amount IS NULL OR refund_amount >= 0)) NOT VALID");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_paid_check');
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_refund_check');
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_paid_check CHECK ((paid_at IS NOT NULL) = (status IN ('paid', 'shipped', 'delivered', 'returned') OR cancellation_reason IS NOT DISTINCT FROM 'staff'))");
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_refund_check CHECK ((refund_amount IS NULL) = (refund_due_at IS NULL) AND (refund_amount IS NOT NULL) = (status = 'returned' OR cancellation_reason IS NOT DISTINCT FROM 'staff') AND (refund_amount IS NULL OR refund_amount >= 0))");
    }
}
