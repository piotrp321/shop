<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The flag `demo` of an order (docs/features/demo-data/spec.md, "Flaga `demo`"): true only for the orders of the demo
 * data generator, which the retention of personal data (docs/features/privacy/spec.md) leaves alone. Three statements in
 * one transaction: the column with the constant default true (only the catalog changes, the table is not rewritten,
 * so every existing order is demo), the default false for every new order, and false for the existing orders outside
 * the verified range of the generator.
 *
 * The range has the definition of demo-data:verify (OrdersVerifier): the number index (the number less the first
 * number, OrderNumber::FIRST) from 0 to below the orders of the largest profile of fixtures/demo-data/profiles.yaml whose
 * whole range exists (as many orders in it as the profile has). Without such a profile (the seed, tests, an empty
 * database) every order is real. A visitor's order never has a number in the range: the generator moves the sequence
 * past it. The numbers are copied here (a migration calls no code of the application) and serve only this migration;
 * from now on the flag is the only criterion.
 */
final class Version20261206130000AddOrderDemoFlag extends AbstractMigration
{
    /** OrderNumber::FIRST. */
    private const int FIRST_NUMBER = 100001;
    /** The orders of the profiles of fixtures/demo-data/profiles.yaml, largest first: full, server, medium, small. */
    private const array PROFILE_ORDERS = [50_000_000, 10_000_000, 1_000_000, 5_000];

    public function getDescription(): string
    {
        return 'The flag demo of ordering_order: true for the verified range of the demo data generator, false for every other order.';
    }

    public function up(Schema $schema): void
    {
        $range = $this->completeRange();
        $this->addSql('ALTER TABLE ordering_order ADD COLUMN demo BOOLEAN NOT NULL DEFAULT true');
        $this->addSql('ALTER TABLE ordering_order ALTER COLUMN demo SET DEFAULT false');
        $index = \sprintf('(CAST(substr(number, 3) AS bigint) - %d)', self::FIRST_NUMBER);
        $this->addSql(0 === $range
            ? 'UPDATE ordering_order SET demo = false'
            : \sprintf('UPDATE ordering_order SET demo = false WHERE NOT (%1$s >= 0 AND %1$s < %2$d)', $index, $range));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ordering_order DROP COLUMN demo');
    }

    /**
     * The orders of the largest profile whose whole range exists, 0 when none does; one pass over the table.
     */
    private function completeRange(): int
    {
        $index = \sprintf('CAST(substr(number, 3) AS bigint) - %d', self::FIRST_NUMBER);
        $counts = array_map(
            static fn (int $orders): string => \sprintf('count(*) FILTER (WHERE i >= 0 AND i < %d)', $orders),
            self::PROFILE_ORDERS,
        );
        $existing = $this->connection->fetchNumeric(\sprintf('SELECT %s FROM (SELECT %s AS i FROM ordering_order) o', implode(', ', $counts), $index));
        \assert(\is_array($existing));
        foreach (self::PROFILE_ORDERS as $position => $orders) {
            if ($orders === (int) $existing[$position]) {
                return $orders;
            }
        }

        return 0;
    }
}
