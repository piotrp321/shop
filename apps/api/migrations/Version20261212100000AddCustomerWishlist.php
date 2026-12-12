<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212100000AddCustomerWishlist extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Favourite products of customers (docs/features/wishlist/spec.md).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE customer_wishlist_item (customer_id VARCHAR(255) NOT NULL, product_id UUID NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, checked_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (customer_id, product_id))');
        $this->addSql('CREATE INDEX customer_wishlist_item_checked_idx ON customer_wishlist_item (checked_at, customer_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE customer_wishlist_item');
    }
}
