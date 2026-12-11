<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The immutable public number of a product, given by PostgreSQL on insert, replaces the stored slug
 * (docs/features/storefront-urls/spec.md, "Publiczne ID produktu"). The upper bound is Number.MAX_SAFE_INTEGER, so the
 * number stays exact in JSON, Elasticsearch and TypeScript.
 */
final class Version20261210120000ProductPublicIdWithoutSlug extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds catalog_product.public_id (identity, unique) and drops catalog_product.slug.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_product ADD public_id BIGINT GENERATED ALWAYS AS IDENTITY (START WITH 1 MAXVALUE 9007199254740991) NOT NULL');
        $this->addSql('ALTER TABLE catalog_product ADD CONSTRAINT catalog_product_public_id_key UNIQUE (public_id)');
        $this->addSql('DROP INDEX catalog_product_slug_key');
        $this->addSql('ALTER TABLE catalog_product DROP COLUMN slug');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_product ADD slug VARCHAR(200) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX catalog_product_slug_key ON catalog_product (slug)');
        $this->addSql('ALTER TABLE catalog_product DROP COLUMN public_id');
    }
}
