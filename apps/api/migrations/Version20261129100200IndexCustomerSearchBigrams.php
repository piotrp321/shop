<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The bigram indexes of the search of the customer list by a fragment that has no trigram to narrow it (`#!#`, `---`,
 * `a.b`, `ab-cd`): on lower(email) and lower(full_name), the expressions of the trigram indexes
 * (Version20261116090100IndexCustomerSearch), joined by OR as those are. DbalCustomerReader repeats the expressions as
 * they are, which is what lets the planner use the indexes. The function is from
 * Version20261129100000CreateOrderingTextBigrams.
 *
 * Built CONCURRENTLY, as in Version20261116090100IndexCustomerSearch: the migration is not transactional, an INVALID
 * index of a name left by a failed build is dropped first, so a retried Job `migrate` builds it anew, and a valid one
 * is left as it is.
 */
final class Version20261129100200IndexCustomerSearchBigrams extends AbstractMigration
{
    private const array INDEXES = [
        'ordering_customer_email_bigrams_idx' => 'USING gin (ordering_text_bigrams(lower(email)))',
        'ordering_customer_name_bigrams_idx' => 'USING gin (ordering_text_bigrams(lower(full_name)))',
    ];

    public function getDescription(): string
    {
        return 'Bigram GIN indexes on the email and the name of ordering_customer for the search by a fragment without a trigram, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $name => $definition) {
            if ($this->isInvalid($name)) {
                $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
            }
            $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.$name.' ON ordering_customer '.$definition);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
        }
    }

    private function isInvalid(string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [$name],
        );
    }
}
