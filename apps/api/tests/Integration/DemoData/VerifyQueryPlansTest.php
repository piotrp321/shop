<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Profile\RunContext;
use App\DemoData\Profile\RunContextFactory;
use App\DemoData\Verify\OrdersVerifier;
use App\DemoData\Verify\SearchIndexVerifier;
use App\DemoData\Verify\SeedCatalog;
use App\Pricing\Domain\Tax\VatRates;
use App\Tests\Support\AnalyzedPlan;
use App\Tests\Support\RecordingConnection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The plans of the queries of the W13 checks of demo-data:verify (docs/features/performance-program/spec.md) on the data
 * of every database step of the profile small, as the planner chooses them after the ANALYZE of bin/generate-demo: the
 * rows each table reads are bounded by what the check looks at (the payments once, the sampled products and their
 * variants, the changed variants, the orders of the scope), never by the size of a big table times a loop, so the checks
 * end on the data of the profile server (#980 is the class of plans this guards against).
 *
 * The plan of a query is taken while the check runs (a temporary table of its scope exists only then), on the same
 * connection of the test transaction. The plans of the scoped and the sampled reads are taken with sequential scans steered
 * off (the tables of small are too small for the planner to prefer an index): they show that a read bounded by the scope
 * exists; the full check of the payments is planned as the planner chooses.
 */
final class VerifyQueryPlansTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    private const string PAID_TWICE = "p.status = 'succeeded' AND p.refund_required_reason IS NULL GROUP BY p.order_id";
    private const string SAMPLE_POINTS = 'SELECT id FROM catalog_product WHERE id = ANY';
    private const string CHANGED = 'FROM demo_verify_index_variant c JOIN catalog_product_variant v';
    private const string EXPECTED = 'LEFT JOIN inventory_stock_item s ON s.variant_id = v.id';
    private const int SAMPLE = 20;

    /** @var array<string, AnalyzedPlan> */
    private array $plans = [];

    /** @var array<string, int> */
    private array $scopeSizes = [];

    /** Whether the plans are taken with sequential scans steered off (a lookup by an index must exist). */
    private bool $steer = true;

    public function testTheFullCheckOfThePaymentsReadsEachTableOnce(): void
    {
        $this->allSteps();
        // The plan the planner picks on its own: one pass over each table is what this check is allowed.
        $this->steer = false;

        $this->ordersVerifier()->violations($this->context());

        $plan = $this->plans[self::PAID_TWICE];
        self::assertLessThanOrEqual($this->rows('payment_payment'), $plan->rowsRead('payment_payment'), $plan->text);
        self::assertLessThanOrEqual($this->rows('ordering_order'), $plan->rowsRead('ordering_order'), $plan->text);
    }

    public function testTheScopedCheckOfThePaymentsReadsOnlyThePaymentsOfTheScope(): void
    {
        $this->allSteps();
        // The last orders placed are the scope (the margin of the scope is 5 minutes before the moment).
        $since = $this->text($this->connection()->fetchOne(
            "SELECT (placed_at + interval '5 minutes')::text FROM ordering_order ORDER BY placed_at DESC OFFSET 30 LIMIT 1",
        ));

        $this->ordersVerifier()->violations($this->context(), $since);

        $plan = $this->plans[self::PAID_TWICE];
        $scope = $this->int($this->connection()->fetchOne('SELECT count(*) FROM demo_verify_order'));
        self::assertLessThan($this->rows('ordering_order') / 10, $scope, 'the scope is a small part of the orders');
        $payments = $this->int($this->connection()->fetchOne('SELECT count(*) FROM payment_payment p JOIN demo_verify_order c ON c.order_id = p.order_id'));
        // EXPLAIN gives the rows of a loop rounded to two decimals, so the product with the loops may pass the count by a few.
        self::assertLessThanOrEqual((int) ceil($payments * 1.05) + 1, $plan->rowsRead('payment_payment'), $plan->text);
        self::assertLessThanOrEqual($scope, $plan->rowsRead('ordering_order'), $plan->text);
    }

    public function testTheIndexCheckReadsOnlyTheSampledProductsTheirVariantsAndTheChangedVariants(): void
    {
        $this->allSteps();
        $changed = $this->connection()->fetchFirstColumn('SELECT variant_id FROM pricing_variant_price ORDER BY variant_id LIMIT 10');
        // After the moment less its margin, but not after the moment: only these variants changed.
        $this->connection()->executeStatement(
            "UPDATE pricing_variant_price SET updated_at = clock_timestamp() + interval '1 hour' WHERE variant_id = ANY(CAST(? AS uuid[]))",
            ['{'.implode(',', array_map($this->text(...), $changed)).'}'],
        );
        $since = $this->text($this->connection()->fetchOne("SELECT (clock_timestamp() + interval '1 hour 1 minute')::text"));
        $verifier = $this->searchIndexVerifier();

        $sample = $verifier->sample($this->context(), self::SAMPLE, $since);
        $verifier->differences($sample);

        $points = $this->plans[self::SAMPLE_POINTS];
        self::assertLessThanOrEqual(self::SAMPLE, $points->rowsRead('catalog_product'), $points->text);
        $changes = $this->plans[self::CHANGED];
        self::assertSame(10, $this->scopeSizes[self::CHANGED]);
        // A merge join reads one row past the last match.
        self::assertLessThanOrEqual(11, $changes->rowsRead('catalog_product_variant'), $changes->text);

        $expected = $this->plans[self::EXPECTED];
        $variants = $this->int($this->connection()->fetchOne('SELECT count(*) FROM catalog_product_variant WHERE product_id = ANY(CAST(? AS uuid[]))', ['{'.implode(',', $sample).'}']));
        $categoryPromotions = $this->int($this->connection()->fetchOne("SELECT count(*) FROM pricing_promotion WHERE type = 'catalog' AND category_id IS NOT NULL"));
        // Each variant once, and once more for each promotion of a category that asks for the categories of its product, at
        // each of the two moments.
        $bound = $variants * (1 + 2 * $categoryPromotions);
        foreach (['catalog_product', 'catalog_product_variant', 'pricing_variant_price', 'inventory_stock_item'] as $table) {
            self::assertLessThanOrEqual($bound, $expected->rowsRead($table), $table."\n".$expected->text);
            self::assertLessThan($this->rows($table), $bound, 'the bound is below the size of '.$table);
        }
    }

    private function ordersVerifier(): OrdersVerifier
    {
        $people = self::getContainer()->get(PersonDictionaries::class);
        $seed = self::getContainer()->get(SeedCatalog::class);
        self::assertInstanceOf(PersonDictionaries::class, $people);
        self::assertInstanceOf(SeedCatalog::class, $seed);

        return new OrdersVerifier($this->recording(), $people, $seed);
    }

    private function searchIndexVerifier(): SearchIndexVerifier
    {
        $clients = self::getContainer()->get('test.'.ElasticsearchClientFactory::class);
        $rates = self::getContainer()->get(VatRates::class);
        $alias = self::getContainer()->getParameter('app.search.alias');
        self::assertInstanceOf(ElasticsearchClientFactory::class, $clients);
        self::assertInstanceOf(VatRates::class, $rates);
        self::assertIsString($alias);

        return new SearchIndexVerifier($this->recording(), $clients->create(5.0), $alias, $rates);
    }

    /**
     * A connection that takes the plan of each watched query right before it runs.
     */
    private function recording(): RecordingConnection
    {
        $recording = RecordingConnection::like($this->connection());
        $recording->beforeQuery = function (string $sql) use ($recording): void {
            foreach ([self::PAID_TWICE, self::SAMPLE_POINTS, self::CHANGED, self::EXPECTED] as $watched) {
                if (str_contains($sql, $watched)) {
                    // On the small tables of the profile small the planner may rightly prefer a sequential scan; on the
                    // profile server only a lookup by an index keeps the read bounded by the scope, so it has to exist.
                    $this->connection()->executeStatement($this->steer ? 'SET enable_seqscan = off' : 'RESET enable_seqscan');
                    $this->plans[$watched] = AnalyzedPlan::ofTheLastQuery($recording, $this->connection());
                    $this->connection()->executeStatement('RESET enable_seqscan');
                    if (self::CHANGED === $watched) {
                        $this->scopeSizes[$watched] = $this->int($this->connection()->fetchOne('SELECT count(*) FROM demo_verify_index_variant'));
                    }
                }
            }
        };

        return $recording;
    }

    private function rows(string $table): int
    {
        return $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table));
    }

    private function context(): RunContext
    {
        $factory = self::getContainer()->get(RunContextFactory::class);
        self::assertInstanceOf(RunContextFactory::class, $factory);

        return $factory->create('small', null, null, self::ANCHOR, null);
    }
}
