<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\Sql;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The steps of the generator run in the process of the test, on shop_test, in the transaction of the test (rolled back
 * after it): no bin/seed-demo, no purge of the cache of the store.
 */
trait RunsDemoDataSteps
{
    /** The tables of the catalog the generator fills. */
    private const array CATALOG_TABLES = ['catalog_category', 'catalog_product', 'catalog_product_variant', 'catalog_product_category'];

    private const string ANCHOR = '2026-11-17T00:00:00Z';

    /**
     * @param array<string, mixed> $input
     */
    private function step(string $name, array $input = [], bool $options = true): CommandTester
    {
        // The kernel of the test when it has one (a functional test keeps the one of its client), else a booted one.
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find($name));
        // The tests take the photos from fixtures/images: they have no access to the photo pool.
        $local = \in_array($name, ['demo-data:products', 'demo-data:photos'], true) ? ['--local-photos' => true] : [];
        $tester->execute($options ? $input + $local + ['--demo-profile' => 'small', '--anchor' => self::ANCHOR] : $input);
        if ('demo-data:invoices' === $name && Command::SUCCESS === $tester->getStatusCode()) {
            // The step turns nested loops off until the end of its transaction (InvoicesLoader). bin/generate-demo runs every
            // step in a process of its own; here that transaction is a savepoint of the transaction of the test, so without
            // the reset the planner would go without nested loops in every later query of the test.
            $this->connection()->executeStatement('RESET enable_nestloop');
        }

        return $tester;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function succeeds(string $name, array $input = [], bool $options = true): CommandTester
    {
        $tester = $this->step($name, $input, $options);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $name.': '.$tester->getDisplay());

        return $tester;
    }

    /**
     * demo-data:verify on the data of the steps of the database. The steps do not write the search index, so its check is
     * left out unless the test asks for it (`--index-sample`).
     *
     * @param array<string, mixed> $input
     */
    private function verify(array $input = []): CommandTester
    {
        return $this->step('demo-data:verify', $input + ['--index-sample' => 0]);
    }

    private function catalogSteps(): void
    {
        $this->succeeds('demo-data:categories');
        $this->succeeds('demo-data:products');
        $this->succeeds('demo-data:photos');
        $this->analyze();
    }

    /**
     * demo-data:analyze in the transaction of the test, after the steps that load the rows the test then reads.
     * PostgreSQL plans the joins of those reads well only with the statistics of the loaded tables, and the rows of a test
     * are never committed: a vacuum of another session (autovacuum, after the rollback of an earlier test) counts none
     * of them and leaves the planner expecting empty tables, so every join becomes a nested loop over whole tables
     * (StepsPlannerStatisticsTest). ANALYZE counts the rows of its own transaction and keeps its lock until the rollback,
     * so autovacuum skips these tables for the rest of the test.
     */
    private function analyze(): void
    {
        $this->succeeds('demo-data:analyze', [], false);
    }

    /**
     * The steps of the catalog (the products step writes their prices with their history) and of the promotions and the
     * discount codes, and the ANALYZE that bin/generate-demo runs before demo-data:verify: the checks of the prices join
     * the big tables ({@see analyze()}).
     */
    private function generatedSteps(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $this->analyze();
    }

    /**
     * Every step of the database in the order of bin/generate-demo (the accounts are left out: they live in Keycloak),
     * with the ANALYZE before demo-data:verify.
     */
    private function allSteps(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $this->orderSteps();
        $this->analyze();
    }

    /**
     * The steps of the orders: the number sequence (bin/generate-demo takes it right after the reset), the orders, the
     * stock and the documents after them.
     */
    private function orderSteps(): void
    {
        $this->succeeds('demo-data:order-numbers');
        $this->succeeds('demo-data:orders');
        $this->succeeds('demo-data:stock');
        $this->succeeds('demo-data:invoices');
        $this->succeeds('demo-data:reviews');
    }

    private function pricingSteps(): void
    {
        $this->succeeds('demo-data:promotions');
    }

    private function int(mixed $value): int
    {
        return Sql::int($value);
    }

    private function text(mixed $value): string
    {
        return Sql::string($value);
    }

    /** The rows the planner expects in a table (the estimate of EXPLAIN, from the statistics in pg_class). */
    private function estimatedRows(string $table): int
    {
        $plan = json_decode(Sql::string($this->connection()->fetchOne('EXPLAIN (FORMAT JSON) SELECT * FROM '.$table)), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);
        self::assertIsArray($plan[0] ?? null);
        self::assertIsArray($plan[0]['Plan'] ?? null);

        return Sql::int($plan[0]['Plan']['Plan Rows'] ?? null);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function emptyCatalog(): void
    {
        $this->connection()->executeStatement('TRUNCATE catalog_product_category, catalog_product_variant, catalog_product, catalog_category_redirect, catalog_category, catalog_category_reindex_batch, catalog_category_reindex, pricing_variant_price, pricing_price_history');
    }

    /**
     * An md5 per table over the rows in the order of their keys (the tables of the catalog and the prices the products step
     * writes); the table of a fresh shop_test has no seed rows. The public id of a product is left out: it is the next
     * number of the identity, which a reset does not restart (a number is never used again).
     *
     * @return array<string, string>
     */
    private function checksums(Connection $connection): array
    {
        $sums = [];
        foreach ([...self::CATALOG_TABLES, 'pricing_variant_price', 'pricing_price_history'] as $table) {
            $order = match ($table) {
                'catalog_product_category' => 't.product_id, t.category_id',
                'pricing_variant_price' => 't.variant_id',
                default => 't.id',
            };
            $row = 'catalog_product' === $table ? "(to_jsonb(t) - 'public_id')::text" : 't::text';
            $sums[$table] = Sql::string($connection->fetchOne(\sprintf("SELECT coalesce(md5(string_agg(%s, '|' ORDER BY %s)), 'empty') FROM %s t", $row, $order, $table)));
        }

        return $sums;
    }
}
