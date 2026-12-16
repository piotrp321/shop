<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The profile of a staff member (the key of an own avatar) and the panel notifications with their reads
 * (docs/features/staff-profile/spec.md), the schema only.
 */
final class Version20261213150000AddStaffProfileAndNotifications extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Staff profiles, panel notifications and their reads.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE backoffice_staff_profile (staff_id VARCHAR(255) NOT NULL, avatar_key VARCHAR(120) DEFAULT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (staff_id))');
        $this->addSql('CREATE TABLE backoffice_notification (id UUID NOT NULL, type VARCHAR(40) NOT NULL, subject_id UUID NOT NULL, occurred_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, recipient_staff_id VARCHAR(255) DEFAULT NULL, label VARCHAR(100) DEFAULT NULL, xact_id BIGINT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX backoffice_notification_occurrence_uniq ON backoffice_notification (type, subject_id, occurred_at)');
        $this->addSql('CREATE INDEX backoffice_notification_occurred_idx ON backoffice_notification (occurred_at, id)');
        // The two branches of what a member sees (own, or of a type of their role) by the writing transaction: the unread
        // counter of every open panel reads only what is above the read mark of the member.
        $this->addSql('CREATE INDEX backoffice_notification_recipient_idx ON backoffice_notification (recipient_staff_id, xact_id) WHERE (recipient_staff_id IS NOT NULL)');
        $this->addSql('CREATE INDEX backoffice_notification_group_idx ON backoffice_notification (type, xact_id) WHERE (recipient_staff_id IS NULL)');
        $this->addSql('CREATE TABLE backoffice_notification_read_mark (staff_id VARCHAR(255) NOT NULL, read_snapshot TEXT NOT NULL, xact_id BIGINT NOT NULL, PRIMARY KEY (staff_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE backoffice_notification_read_mark');
        $this->addSql('DROP TABLE backoffice_notification');
        $this->addSql('DROP TABLE backoffice_staff_profile');
    }
}
