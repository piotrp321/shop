<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The Idempotency-Key of the creations through the panel (docs/features/admin-idempotency/spec.md). No data.
 */
final class Version20261216160000CreateAdminCreationKey extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The keys of the creations through the panel: the staff member, the key, the fingerprint and the created object.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE admin_creation_key (actor_id VARCHAR(255) NOT NULL, idempotency_key VARCHAR(100) NOT NULL, fingerprint VARCHAR(64) NOT NULL, resource_id UUID NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (actor_id, idempotency_key))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE admin_creation_key');
    }
}
