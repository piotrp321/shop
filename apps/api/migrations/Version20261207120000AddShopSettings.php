<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The business settings of the shop (docs/features/invoicing/spec.md, "Configuration"): one row with typed columns,
 * which the CHECK keeps the only one, created here with the fictional seller of the demo (a NIP with a valid
 * checksum), the KSeF fake on and without simulated rejections.
 */
final class Version20261207120000AddShopSettings extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The table configuration_shop_settings with its one row.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE configuration_shop_settings (id SMALLINT NOT NULL, seller_name VARCHAR(200) NOT NULL, seller_nip VARCHAR(10) NOT NULL, seller_street VARCHAR(100) NOT NULL, seller_postal_code VARCHAR(6) NOT NULL, seller_city VARCHAR(60) NOT NULL, ksef_enabled BOOLEAN NOT NULL, ksef_simulate_rejections BOOLEAN NOT NULL, version INT DEFAULT 1 NOT NULL, PRIMARY KEY (id), CONSTRAINT configuration_shop_settings_one_row CHECK (id = 1))');
        $this->addSql("INSERT INTO configuration_shop_settings (id, seller_name, seller_nip, seller_street, seller_postal_code, seller_city, ksef_enabled, ksef_simulate_rejections, version) VALUES (1, 'Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', true, false, 1)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE configuration_shop_settings');
    }
}
