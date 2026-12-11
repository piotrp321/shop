<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211150000AddProductReviews extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ratings and reviews of products (docs/features/reviews/spec.md): review_product_review with one review per product and customer, review_product_rating with the published ratings of each product.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE review_product_review (
                id UUID NOT NULL,
                product_id UUID NOT NULL,
                customer_id VARCHAR(255) NOT NULL,
                author_name VARCHAR(60) NOT NULL,
                rating SMALLINT NOT NULL,
                body TEXT DEFAULT NULL,
                status VARCHAR(20) NOT NULL,
                submitted_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                moderated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                moderated_by VARCHAR(255) DEFAULT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT review_product_review_rating_check CHECK (rating BETWEEN 1 AND 5),
                CONSTRAINT review_product_review_status_check CHECK (status IN ('pending', 'approved', 'rejected')),
                CONSTRAINT review_product_review_moderation_check CHECK ((moderated_at IS NULL) = (moderated_by IS NULL) AND (moderated_at IS NULL) = (status = 'pending'))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX review_product_review_product_customer_key ON review_product_review (product_id, customer_id)');
        $this->addSql("CREATE INDEX review_product_review_published_idx ON review_product_review (product_id, moderated_at, id) WHERE ((status)::text = 'approved'::text)");
        $this->addSql('CREATE INDEX review_product_review_status_submitted_idx ON review_product_review (status, submitted_at, id)');
        $this->addSql('CREATE INDEX review_product_review_submitted_idx ON review_product_review (submitted_at, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE review_product_rating (
                product_id UUID NOT NULL,
                stars_1 INT DEFAULT 0 NOT NULL,
                stars_2 INT DEFAULT 0 NOT NULL,
                stars_3 INT DEFAULT 0 NOT NULL,
                stars_4 INT DEFAULT 0 NOT NULL,
                stars_5 INT DEFAULT 0 NOT NULL,
                PRIMARY KEY (product_id),
                CONSTRAINT review_product_rating_counts_check CHECK (stars_1 >= 0 AND stars_2 >= 0 AND stars_3 >= 0 AND stars_4 >= 0 AND stars_5 >= 0)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE review_product_rating');
        $this->addSql('DROP TABLE review_product_review');
    }
}
