<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203120000CreateDemoDataVerification extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'demo_data_verification: the moment up to which demo-data:verify has verified the orders and the stock (the scoped W13 relies on it).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE demo_data_verification (id SMALLINT NOT NULL, full_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, through_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, PRIMARY KEY (id), CONSTRAINT demo_data_verification_single_row_check CHECK (id = 1))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE demo_data_verification');
    }
}
