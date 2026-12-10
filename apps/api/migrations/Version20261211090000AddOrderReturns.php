<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211090000AddOrderReturns extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Many returns of an order (docs/features/post-sale/spec.md): ordering_order_return with the pieces, the refund and the restock of each; ordering_order keeps the refund of a cancellation and a summary of the pending refunds for the list of the refunds to do; ordering_return_request with the requests of the customers.';
    }

    public function up(Schema $schema): void
    {
        // Schema only (apps/api/CLAUDE.md): the returns stored in the row of the order are not copied; the demo data is
        // generated anew, and a database with returned orders fails the new refund check of ordering_order.
        $this->addSql(<<<'SQL'
            CREATE TABLE ordering_order_return (
                id UUID NOT NULL,
                order_id UUID NOT NULL,
                sequence INT NOT NULL,
                registered_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                staff_id VARCHAR(255) NOT NULL,
                staff_username VARCHAR(255) NOT NULL,
                note VARCHAR(500) NOT NULL,
                lines JSONB NOT NULL,
                refund_amount BIGINT NOT NULL,
                refund_due_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                refund_completed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                refund_completed_by_staff_id VARCHAR(255) DEFAULT NULL,
                refund_completed_by_username VARCHAR(255) DEFAULT NULL,
                refund_note VARCHAR(500) DEFAULT NULL,
                restocked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                restocked_by_staff_id VARCHAR(255) DEFAULT NULL,
                restocked_by_username VARCHAR(255) DEFAULT NULL,
                restock_note VARCHAR(500) DEFAULT NULL,
                restock_lines JSONB DEFAULT NULL,
                request_id UUID DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT ordering_order_return_order_id_fk FOREIGN KEY (order_id) REFERENCES ordering_order (id),
                CONSTRAINT ordering_order_return_sequence_check CHECK (sequence >= 1),
                CONSTRAINT ordering_order_return_lines_check CHECK (jsonb_typeof(lines) = 'array' AND jsonb_array_length(lines) > 0),
                CONSTRAINT ordering_order_return_refund_check CHECK (refund_amount >= 0),
                CONSTRAINT ordering_order_return_refund_completed_check CHECK ((refund_completed_at IS NULL) = (refund_completed_by_staff_id IS NULL) AND (refund_completed_at IS NULL) = (refund_completed_by_username IS NULL) AND (refund_note IS NULL OR refund_completed_at IS NOT NULL)),
                CONSTRAINT ordering_order_return_restock_check CHECK ((restocked_at IS NULL AND restocked_by_staff_id IS NULL AND restocked_by_username IS NULL AND restock_lines IS NULL AND restock_note IS NULL) OR (restocked_at IS NOT NULL AND restocked_by_staff_id IS NOT NULL AND restocked_by_username IS NOT NULL AND restock_lines IS NOT NULL AND jsonb_typeof(restock_lines) = 'array'))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX ordering_order_return_order_sequence_key ON ordering_order_return (order_id, sequence)');
        $this->addSql('CREATE UNIQUE INDEX ordering_order_return_request_id_key ON ordering_order_return (request_id)');
        $this->addSql('CREATE INDEX ordering_order_return_order_id_idx ON ordering_order_return (order_id)');
        // The email of each return, once (the shape of ordering_order_notification, DbalNotificationLedger).
        $this->addSql("CREATE TABLE ordering_order_return_notification (return_id UUID NOT NULL, kind VARCHAR(20) NOT NULL, claimed_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (return_id, kind), CONSTRAINT ordering_order_return_notification_kind_check CHECK (kind IN ('return_received')), CONSTRAINT ordering_order_return_notification_sent_check CHECK (sent_at IS NULL OR claimed_until IS NULL))");
        $this->addSql('CREATE INDEX ordering_order_return_notification_return_id_idx ON ordering_order_return_notification (return_id)');
        $this->addSql('ALTER TABLE ordering_order_return_notification ADD CONSTRAINT ordering_order_return_notification_return_fk FOREIGN KEY (return_id) REFERENCES ordering_order_return (id) NOT DEFERRABLE');

        // The return and complaint requests of the customers; an accepted one points at the return it made (the key of
        // the return to its request is a unique column only, written in the same transaction, to keep the tables free of
        // a cycle of foreign keys).
        $this->addSql(<<<'SQL'
            CREATE TABLE ordering_return_request (
                id UUID NOT NULL,
                order_id UUID NOT NULL,
                sequence INT NOT NULL,
                kind VARCHAR(20) NOT NULL,
                reason VARCHAR(30) DEFAULT NULL,
                description TEXT DEFAULT NULL,
                demo BOOLEAN DEFAULT false NOT NULL,
                lines JSONB NOT NULL,
                submitted_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                idempotency_key VARCHAR(100) NOT NULL,
                request_fingerprint VARCHAR(64) NOT NULL,
                status VARCHAR(20) NOT NULL,
                decided_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                decided_by_staff_id VARCHAR(255) DEFAULT NULL,
                decided_by_username VARCHAR(255) DEFAULT NULL,
                rejection_reason VARCHAR(500) DEFAULT NULL,
                return_id UUID DEFAULT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT ordering_return_request_order_id_fk FOREIGN KEY (order_id) REFERENCES ordering_order (id),
                CONSTRAINT ordering_return_request_return_id_fk FOREIGN KEY (return_id) REFERENCES ordering_order_return (id),
                CONSTRAINT ordering_return_request_sequence_check CHECK (sequence >= 1),
                CONSTRAINT ordering_return_request_kind_check CHECK (kind IN ('withdrawal', 'complaint')),
                CONSTRAINT ordering_return_request_reason_check CHECK (reason IS NULL OR (kind = 'withdrawal' AND reason IN ('changed_mind', 'wrong_size', 'not_as_expected', 'other')) OR (kind = 'complaint' AND reason IN ('damaged', 'defective', 'not_as_described', 'wrong_item', 'other'))),
                CONSTRAINT ordering_return_request_lines_check CHECK (jsonb_typeof(lines) = 'array' AND jsonb_array_length(lines) > 0),
                CONSTRAINT ordering_return_request_status_check CHECK (status IN ('submitted', 'accepted', 'rejected')),
                CONSTRAINT ordering_return_request_decision_check CHECK ((status = 'submitted') = (decided_at IS NULL) AND (decided_at IS NULL) = (decided_by_staff_id IS NULL) AND (decided_at IS NULL) = (decided_by_username IS NULL) AND (status = 'accepted') = (return_id IS NOT NULL) AND (status = 'rejected') = (rejection_reason IS NOT NULL))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX ordering_return_request_order_sequence_key ON ordering_return_request (order_id, sequence)');
        $this->addSql('CREATE UNIQUE INDEX ordering_return_request_order_key_key ON ordering_return_request (order_id, idempotency_key)');
        $this->addSql('CREATE UNIQUE INDEX ordering_return_request_return_id_key ON ordering_return_request (return_id)');
        $this->addSql('CREATE INDEX ordering_return_request_order_id_idx ON ordering_return_request (order_id)');
        $this->addSql('CREATE INDEX ordering_return_request_status_submitted_idx ON ordering_return_request (status, submitted_at, id)');
        $this->addSql('CREATE INDEX ordering_return_request_submitted_idx ON ordering_return_request (submitted_at, id)');
        $this->addSql('CREATE INDEX ordering_return_request_retention_idx ON ordering_return_request (submitted_at, id) WHERE ((NOT demo) AND (description IS NOT NULL))');
        // The emails of each request, once (DbalNotificationLedger).
        $this->addSql("CREATE TABLE ordering_return_request_notification (request_id UUID NOT NULL, kind VARCHAR(20) NOT NULL, claimed_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (request_id, kind), CONSTRAINT ordering_return_request_notification_kind_check CHECK (kind IN ('request_received', 'request_rejected')), CONSTRAINT ordering_return_request_notification_sent_check CHECK (sent_at IS NULL OR claimed_until IS NULL))");
        $this->addSql('CREATE INDEX ordering_return_request_notification_request_id_idx ON ordering_return_request_notification (request_id)');
        $this->addSql('ALTER TABLE ordering_return_request_notification ADD CONSTRAINT ordering_return_request_notification_request_fk FOREIGN KEY (request_id) REFERENCES ordering_return_request (id) NOT DEFERRABLE');

        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_restock_check');
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_return_lines_check');
        $this->addSql('ALTER TABLE ordering_order DROP restocked_at, DROP restocked_by_staff_id, DROP restocked_by_username, DROP restock_note, DROP restock_lines, DROP return_lines');
        // The refund in the row of the order is the one of a paid order cancelled by staff only (P13).
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_refund_check');
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_refund_check CHECK ((refund_amount IS NULL) = (refund_due_at IS NULL) AND (refund_amount IS NOT NULL) = (cancellation_reason IS NOT DISTINCT FROM 'staff' AND paid_at IS NOT NULL) AND (refund_amount IS NULL OR refund_amount >= 0))");
        $this->addSql('ALTER TABLE ordering_order ADD pending_refund_amount BIGINT DEFAULT NULL, ADD pending_refund_due_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_pending_refund_check CHECK ((pending_refund_amount IS NULL) = (pending_refund_due_at IS NULL) AND (pending_refund_amount IS NULL OR pending_refund_amount >= 0))');
        // The refunds to do, nearest due date first (pending_refund_due_at ASC, id ASC). The column is new and empty, so
        // the partial index is built at once.
        $this->addSql('DROP INDEX ordering_order_pending_refund_idx');
        $this->addSql('CREATE INDEX ordering_order_pending_refund_due_idx ON ordering_order (pending_refund_due_at, id) WHERE pending_refund_due_at IS NOT NULL');
        // Their export by a key that does not change (E4 of docs/features/csv-transfer/spec.md): the due date moves
        // when one of the refunds of an order is made.
        $this->addSql('CREATE INDEX ordering_order_pending_refund_placed_idx ON ordering_order (placed_at DESC, id DESC) WHERE pending_refund_due_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // Schema only, like up(): the returns are not put back into the rows of the orders.
        $this->addSql('DROP INDEX ordering_order_pending_refund_placed_idx');
        $this->addSql('DROP INDEX ordering_order_pending_refund_due_idx');
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_pending_refund_check');
        $this->addSql('ALTER TABLE ordering_order DROP pending_refund_amount, DROP pending_refund_due_at');
        $this->addSql('ALTER TABLE ordering_order DROP CONSTRAINT ordering_order_refund_check');
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_refund_check CHECK ((refund_amount IS NULL) = (refund_due_at IS NULL) AND (refund_amount IS NOT NULL) = (status = 'returned' OR (cancellation_reason IS NOT DISTINCT FROM 'staff' AND paid_at IS NOT NULL)) AND (refund_amount IS NULL OR refund_amount >= 0))");
        $this->addSql('CREATE INDEX ordering_order_pending_refund_idx ON ordering_order (refund_due_at, id) WHERE refund_amount IS NOT NULL AND refund_completed_at IS NULL');
        $this->addSql('ALTER TABLE ordering_order ADD restocked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, ADD restocked_by_staff_id VARCHAR(255) DEFAULT NULL, ADD restocked_by_username VARCHAR(255) DEFAULT NULL, ADD restock_note VARCHAR(500) DEFAULT NULL, ADD restock_lines JSONB DEFAULT NULL, ADD return_lines JSONB DEFAULT NULL');
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_restock_check CHECK ((restocked_at IS NULL AND restocked_by_staff_id IS NULL AND restocked_by_username IS NULL AND restock_lines IS NULL AND restock_note IS NULL) OR (restocked_at IS NOT NULL AND restocked_by_staff_id IS NOT NULL AND restocked_by_username IS NOT NULL AND restock_lines IS NOT NULL AND jsonb_typeof(restock_lines) = 'array' AND status = 'returned'))");
        $this->addSql("ALTER TABLE ordering_order ADD CONSTRAINT ordering_order_return_lines_check CHECK (return_lines IS NULL OR (returned_at IS NOT NULL AND jsonb_typeof(return_lines) = 'array'))");
        $this->addSql('DROP TABLE ordering_return_request_notification');
        $this->addSql('DROP TABLE ordering_return_request');
        $this->addSql('DROP TABLE ordering_order_return_notification');
        $this->addSql('DROP TABLE ordering_order_return');
    }
}
