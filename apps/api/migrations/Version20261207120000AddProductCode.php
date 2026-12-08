<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207120000AddProductCode extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the code of a product (CSV-TRANSFER, K1), nullable until the backfill step catalog:product-codes gives the stored products the code of their id.';
    }

    public function up(Schema $schema): void
    {
        // A nullable column only changes the catalogue (no rewrite of the table). The application writes the code of
        // every product it saves and reads a missing one as the code of the id (K3).
        $this->addSql('ALTER TABLE catalog_product ADD code VARCHAR(40)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_product DROP code');
    }
}
