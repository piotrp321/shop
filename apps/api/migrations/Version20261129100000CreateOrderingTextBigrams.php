<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The function ordering_text_bigrams(text): the distinct two-character substrings of the text as it is (the callers
 * lower it first). The search of the order list and of the customer list uses the GIN indexes on it
 * (Version20261129100100IndexOrderSearchBigrams, Version20261129100200IndexCustomerSearchBigrams) for a fragment from
 * which pg_trgm extracts no selective trigram (`#!#`, `---`, `a.b`, `ab-cd`): the bigrams of such a fragment are in few
 * rows, and the index only narrows the candidates, the exact condition is still `LIKE` on them. The module Ordering has
 * its own function, apart from the one of the module Catalog.
 *
 * The body must not change once an index exists: the index holds its results.
 */
final class Version20261129100000CreateOrderingTextBigrams extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Function ordering_text_bigrams(text) for the GIN indexes of the search of orders and customers by a fragment.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE OR REPLACE FUNCTION ordering_text_bigrams(text) RETURNS text[] LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT AS $$'
            .' SELECT coalesce(array_agg(DISTINCT substr($1, i, 2)), \'{}\'::text[])'
            .' FROM generate_series(1, greatest(length($1) - 1, 0)) AS i $$',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION IF EXISTS ordering_text_bigrams(text)');
    }
}
