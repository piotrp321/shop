<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The optional address and contact data of a warehouse (docs/features/warehouses/spec.md), the schema only: six
 * nullable columns, so no row is rewritten.
 */
final class Version20261213100000AddWarehouseContact extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The optional street, postal code, city, contact person, e-mail and phone of a warehouse.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventory_warehouse ADD street VARCHAR(200) DEFAULT NULL, ADD postal_code VARCHAR(20) DEFAULT NULL, ADD city VARCHAR(100) DEFAULT NULL, ADD contact_person VARCHAR(100) DEFAULT NULL, ADD email VARCHAR(254) DEFAULT NULL, ADD phone VARCHAR(30) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventory_warehouse DROP street, DROP postal_code, DROP city, DROP contact_person, DROP email, DROP phone');
    }
}
