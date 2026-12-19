<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The batches of a reindexing run are written in parallel by the workers of the index, so the run counts them: how many
 * the producer sent (`total_batches`, null until its last step) and how many the workers wrote (`done_batches`), once
 * each thanks to the key of `catalog_category_reindex_batch`. Small tables of runs, no rewrite of products.
 */
final class Version20261219180000AddCategoryReindexBatchLedger extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'catalog_category_reindex: total_batches, done_batches and the ledger of the batches written.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_category_reindex ADD total_batches INT DEFAULT NULL, ADD done_batches INT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE catalog_category_reindex_batch (run_id UUID NOT NULL, batch INT NOT NULL, PRIMARY KEY (run_id, batch))');
        $this->addSql('ALTER TABLE catalog_category_reindex_batch ADD CONSTRAINT FK_CATEGORY_REINDEX_BATCH_RUN FOREIGN KEY (run_id) REFERENCES catalog_category_reindex (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE catalog_category_reindex_batch');
        $this->addSql('ALTER TABLE catalog_category_reindex DROP total_batches, DROP done_batches');
    }
}
