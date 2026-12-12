<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211210000AddContent extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editable content of the store (docs/features/content/spec.md): content_banner and content_home_section of the home page, content_featured_category (one row), content_page (the information pages).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE content_banner (
                id UUID NOT NULL,
                position SMALLINT NOT NULL,
                image_key VARCHAR(100) NOT NULL,
                image_alt VARCHAR(200) NOT NULL,
                eyebrow VARCHAR(60) DEFAULT NULL,
                title VARCHAR(80) NOT NULL,
                text VARCHAR(200) DEFAULT NULL,
                link_path VARCHAR(200) DEFAULT NULL,
                link_label VARCHAR(40) DEFAULT NULL,
                active BOOLEAN NOT NULL,
                visible_from TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                visible_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT content_banner_position_check CHECK (position BETWEEN 0 AND 999),
                CONSTRAINT content_banner_link_check CHECK (link_path IS NULL OR link_label IS NOT NULL)
            )
            SQL);
        $this->addSql('CREATE INDEX content_banner_position_idx ON content_banner (position, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE content_home_section (
                id UUID NOT NULL,
                kind VARCHAR(20) NOT NULL,
                title VARCHAR(80) NOT NULL,
                category_id UUID DEFAULT NULL,
                position SMALLINT NOT NULL,
                active BOOLEAN NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT content_home_section_kind_check CHECK (kind IN ('new', 'promotions', 'category')),
                CONSTRAINT content_home_section_category_check CHECK ((kind = 'category') = (category_id IS NOT NULL)),
                CONSTRAINT content_home_section_position_check CHECK (position BETWEEN 0 AND 999)
            )
            SQL);
        $this->addSql('CREATE INDEX content_home_section_position_idx ON content_home_section (position, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE content_featured_category (
                id SMALLINT NOT NULL,
                category_ids JSONB NOT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT content_featured_category_single_check CHECK (id = 1)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE content_page (
                slug VARCHAR(40) NOT NULL,
                title VARCHAR(120) NOT NULL,
                lead VARCHAR(400) NOT NULL,
                sections JSONB NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                version INT DEFAULT 1 NOT NULL,
                PRIMARY KEY (slug)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE content_page');
        $this->addSql('DROP TABLE content_featured_category');
        $this->addSql('DROP TABLE content_home_section');
        $this->addSql('DROP TABLE content_banner');
    }
}
