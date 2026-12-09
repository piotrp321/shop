<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209100000DropBackfillLog extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drops the log of the removed data steps.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS app_backfill');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE app_backfill (name VARCHAR(200) NOT NULL, completed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (name))');
    }
}
