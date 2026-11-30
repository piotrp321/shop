<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gathers the statistics of the expressions of the bigram indexes of the search of orders and customers
 * (Version20261129100100IndexOrderSearchBigrams, Version20261129100200IndexCustomerSearchBigrams). PostgreSQL keeps
 * statistics of an indexed expression only from an ANALYZE after the index exists, and the automatic one runs only after
 * a tenth of the table has changed. Without them the planner guesses the share of the rows that hold the bigrams of a
 * fragment without a trigram and may walk the index of the sort through the whole table instead of reading the bigram
 * index: `---` took 7.4 s on 5 million orders, 21 ms once analysed (docs/reports/admin-queries-final-2026-11-29.md).
 *
 * ANALYZE reads a sample of the table under SHARE UPDATE EXCLUSIVE, so reads and writes go on (seconds on millions of
 * rows); a repeated run only gathers them again.
 */
final class Version20261129220000AnalyzeOrderingSearchBigrams extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ANALYZE ordering_order and ordering_customer, so the planner has the statistics of the expressions of their bigram indexes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ANALYZE ordering_order');
        $this->addSql('ANALYZE ordering_customer');
    }

    public function down(Schema $schema): void
    {
        // Statistics are not schema: nothing to undo.
    }
}
