<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211090100ReturnRequestVersionDefault extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The version of a new return request starts at 1, as Doctrine leaves the version column out of the INSERT.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_return_request ALTER version SET DEFAULT 1');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_return_request ALTER version DROP DEFAULT');
    }
}
