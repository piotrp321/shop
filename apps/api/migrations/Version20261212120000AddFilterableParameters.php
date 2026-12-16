<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The global list of the filterable parameters of Catalog (docs/features/es-index/spec.md, D3): one new table, nothing
 * else changes. The seed and the demo data generator fill it.
 */
final class Version20261212120000AddFilterableParameters extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The table catalog_filterable_parameter.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE catalog_filterable_parameter (name_key TEXT NOT NULL, name VARCHAR(60) NOT NULL, PRIMARY KEY (name_key))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE catalog_filterable_parameter');
    }
}
