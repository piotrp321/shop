<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The bigram index of the search of the order list by a fragment that has no trigram to narrow it (`#!#`, `---`,
 * `a.b`, `ab-cd`): on the same lowered number, email and name with U+001F between them as the trigram index
 * (Version20261115140000IndexOrderSearch), so a bigram cannot span two of the fields. DbalBackofficeOrderReader
 * repeats the expression as it is, which is what lets the planner use the index. The function is from
 * Version20261129100000CreateOrderingTextBigrams.
 *
 * Built CONCURRENTLY, as in Version20261115140000IndexOrderSearch: the migration is not transactional, an INVALID
 * index of the name left by a failed build is dropped first, so a retried Job `migrate` builds it anew, and a valid
 * one is left as it is.
 */
final class Version20261129100100IndexOrderSearchBigrams extends AbstractMigration
{
    private const string INDEX = 'ordering_order_search_bigrams_idx';

    public function getDescription(): string
    {
        return 'Bigram GIN index on the number, email and name of ordering_order for the search by a fragment without a trigram, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($this->isInvalid(self::INDEX)) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX." ON ordering_order USING gin (ordering_text_bigrams(lower(number || E'\\x1f' || email || E'\\x1f' || full_name)))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }

    private function isInvalid(string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [$name],
        );
    }
}
