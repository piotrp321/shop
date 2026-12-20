<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\DemoData\Profile\RunContext;
use App\DemoData\Profile\RunContextFactory;
use App\DemoData\Verify\SearchIndexVerifier;
use App\Tests\Support\Search\IndexesProducts;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The search index check of demo-data:verify (W13 of docs/features/performance-program/spec.md) on the data of every
 * database step of the profile small, with the sampled products written to the index of the tests the way the application
 * writes them, and on a document that differs from the database in each compared way.
 */
final class SearchIndexVerifyTest extends KernelTestCase
{
    use IndexesProducts;
    use RunsDemoDataSteps;

    private const int SAMPLE = 20;

    public function testTheSampleIsTheSameForTheSameSeedAndAnotherForAnother(): void
    {
        $this->allSteps();

        $sample = $this->sample();

        self::assertCount(self::SAMPLE, $sample);
        self::assertSame($sample, $this->sample());
        self::assertNotSame($sample, $this->verifier()->sample($this->context('0b6e6c2a-3f1d-4b8e-9a57-2d4c8e1f6a90'), self::SAMPLE, null));
    }

    public function testItPassesWhenTheDocumentsAreTheOnesTheApplicationWrites(): void
    {
        $this->allSteps();
        $this->indexProducts($this->sample());

        $tester = $this->check();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testAPromotionOfACategoryLowersOnlyThePricesOfItsProductsAndItsEndHasAGraceForTheReindex(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $category = $this->text($this->connection()->fetchOne('SELECT primary_category_id FROM catalog_product WHERE id = ?', [$sample[0]]));
        $this->connection()->executeStatement(
            "INSERT INTO pricing_promotion (id, name, benefit_kind, benefit_value, starts_at, ends_at, created_at, updated_at, type, category_id,
                                            combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery)
             VALUES (gen_random_uuid(), 'W13 category', 'percent', 10, now() - interval '1 hour', now() + interval '1 day', now(), now(), 'catalog', ?, false, true, true, true)",
            [$category],
        );
        $inside = $this->int($this->connection()->fetchOne(
            'SELECT count(*) FROM catalog_product cp JOIN catalog_category c ON c.id = cp.primary_category_id WHERE cp.id = ANY(CAST(? AS uuid[])) AND c.path LIKE ?',
            ['{'.implode(',', $sample).'}', '%/'.$category.'/%'],
        ));
        self::assertGreaterThan(0, $inside);
        self::assertLessThan(\count($sample), $inside, 'some products of the sample lie outside the category');
        $this->indexProducts($sample);

        self::assertSame([], $this->verifier()->differences($sample));

        // The promotion ended a moment ago and its reindex has not reached the documents yet: the price of before is accepted.
        $this->connection()->executeStatement("UPDATE pricing_promotion SET ends_at = now() - interval '5 minutes' WHERE name = 'W13 category'");
        self::assertSame([], $this->verifier()->differences($sample));

        // Long past the boundary the documents still show the promotion: a difference of each product of the category.
        $this->connection()->executeStatement("UPDATE pricing_promotion SET ends_at = now() - interval '20 minutes' WHERE name = 'W13 category'");
        // A fresh read (not the expression the assertions above narrowed).
        $verifier = $this->verifier();
        $differences = $verifier->differences($sample);
        // A product of the category whose variants a better promotion covers keeps its price: at most the products inside.
        self::assertNotEmpty($differences);
        self::assertLessThanOrEqual($inside, \count($differences));
        foreach ($differences as $found) {
            self::assertSame('A variant in the search index has not its effective price', $found[0][0]);
        }
    }

    public function testADifferenceOfTheIndexAloneFailsTheRunButKeepsTheRecordOfTheVerifiedDatabase(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        $this->client()->delete(['index' => $this->alias(), 'id' => $sample[1], 'refresh' => 'true']);

        $tester = $this->check();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('violation(s) of the search index', $this->display($tester));
        self::assertNotFalse($this->connection()->fetchOne('SELECT full_at FROM demo_data_verification'));
    }

    public function testAViolationOfTheDatabaseForgetsTheRecordBeforeTheIndexIsRead(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        self::assertSame(Command::SUCCESS, $this->check()->getStatusCode());
        $this->client()->delete(['index' => $this->alias(), 'id' => $sample[1], 'refresh' => 'true']);
        $this->connection()->executeStatement('UPDATE inventory_stock_item SET reserved = reserved + 1 WHERE variant_id = (SELECT min(variant_id::text)::uuid FROM inventory_stock_item)');

        $tester = $this->check();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        // The index is not read (a failure of Elasticsearch could not keep the record), so its difference is not listed.
        self::assertStringNotContainsString('search index', $this->display($tester));
        self::assertFalse($this->connection()->fetchOne('SELECT full_at FROM demo_data_verification'));
    }

    public function testASampleWithoutAnyProductIsNoPass(): void
    {
        $this->allSteps();

        self::assertSame(
            ['The search index check found no product of the seed to compare (another --seed or --demo-profile?)'],
            $this->verifier()->violations($this->context('0b6e6c2a-3f1d-4b8e-9a57-2d4c8e1f6a90'), self::SAMPLE, null, 0),
        );
    }

    public function testItListsAProductWithoutADocument(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        $this->client()->delete(['index' => $this->alias(), 'id' => $sample[3], 'refresh' => 'true']);

        $this->assertViolation('The search index has no document of a product: '.$sample[3].' (missing document); 1 in all.');
    }

    public function testItListsAVariantWhosePriceInTheIndexIsNotItsEffectivePrice(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        [$productId, $sku] = $this->variantOf($sample, 'pr.gross_amount IS NOT NULL');
        // The database changes after the write of the index, so the document keeps the old price.
        $this->connection()->executeStatement('UPDATE pricing_variant_price SET gross_amount = gross_amount + 1 WHERE variant_id = (SELECT id FROM catalog_product_variant WHERE sku = ?)', [$sku]);

        $tester = $this->assertViolation('A variant in the search index has not its effective price: '.$productId.' (SKU '.$sku.': index ');

        self::assertMatchesRegularExpression('/SKU '.preg_quote($sku, '/').': index \d+, database \d+\)/', $this->display($tester));
    }

    public function testItListsAVariantThatIsPurchasableInTheIndexButHasNoUnitLeft(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        [$productId, $sku] = $this->variantOf($sample, 'pr.gross_amount IS NOT NULL AND s.physical - s.reserved > 0');
        $this->connection()->executeStatement('UPDATE inventory_stock_item SET reserved = physical WHERE variant_id = (SELECT id FROM catalog_product_variant WHERE sku = ?)', [$sku]);

        // The verifier itself: the stock changed without its reservation and movement is a violation of the database, and
        // the command does not read the index then.
        self::assertContains(
            'A variant in the search index is not purchasable as its price and stock say: '.$productId.' (SKU '.$sku.': index purchasable, database not purchasable); 1 in all.',
            $this->verifier()->violations($this->context(), self::SAMPLE, null, 0),
        );
    }

    public function testItListsADocumentOfAnotherProductVersion(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        $version = $this->int($this->connection()->fetchOne('SELECT version FROM catalog_product WHERE id = ?', [$sample[0]]));
        $this->connection()->executeStatement('UPDATE catalog_product SET version = version + 1 WHERE id = ?', [$sample[0]]);

        $this->assertViolation(\sprintf('A document of the search index has not the version of its product: %s (index %d, database %d)', $sample[0], $version, $version + 1));
    }

    public function testTheScopedCheckComparesAProductWhosePriceChangedAfterTheVerification(): void
    {
        $this->allSteps();
        $sample = $this->verifier()->sample($this->context(), 1, null);
        // A product outside the random sample of one, written to the index, then its price changes without the index.
        $changed = $this->text($this->connection()->fetchOne('SELECT p.id FROM catalog_product p JOIN catalog_product_variant v ON v.product_id = p.id JOIN pricing_variant_price pr ON pr.variant_id = v.id WHERE p.id <> ALL(CAST(? AS uuid[])) ORDER BY p.id LIMIT 1', ['{'.implode(',', $sample).'}']));
        $this->indexProducts([...$sample, $changed]);
        $this->connection()->executeStatement('INSERT INTO demo_data_verification (id, full_at, through_at) VALUES (1, clock_timestamp(), clock_timestamp())');
        self::assertSame(Command::SUCCESS, $this->check(['--scoped' => true, '--index-sample' => 1])->getStatusCode());
        $this->connection()->executeStatement('UPDATE pricing_variant_price SET gross_amount = gross_amount + 1, updated_at = clock_timestamp() WHERE variant_id = (SELECT v.id FROM catalog_product_variant v JOIN pricing_variant_price pr ON pr.variant_id = v.id WHERE v.product_id = ? ORDER BY v.position LIMIT 1)', [$changed]);

        $tester = $this->check(['--scoped' => true, '--index-sample' => 1]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('A variant in the search index has not its effective price: '.$changed, $this->display($tester));
        // The full check with the same random sample does not meet it.
        self::assertSame(Command::SUCCESS, $this->check(['--index-sample' => 1])->getStatusCode());
    }

    public function testADifferenceThatStaysIsListedAfterTheWait(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        $this->client()->delete(['index' => $this->alias(), 'id' => $sample[0], 'refresh' => 'true']);
        $started = hrtime(true);

        $tester = $this->check(['--index-wait' => 3]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertGreaterThanOrEqual(3.0, (hrtime(true) - $started) / 1e9);
    }

    public function testADifferenceThatDisappearsWithinTheWaitIsNoViolation(): void
    {
        $this->allSteps();
        $sample = $this->sample();
        $this->indexProducts($sample);
        $this->client()->delete(['index' => $this->alias(), 'id' => $sample[0], 'refresh' => 'true']);
        self::assertSame([$sample[0]], array_keys($this->verifier()->differences($sample)));
        // The indexing catches up: the next read of the difference finds the document.
        $this->indexProducts([$sample[0]]);

        self::assertSame([], $this->verifier()->differences($sample));
    }

    /**
     * @return list<string>
     */
    private function sample(): array
    {
        return $this->verifier()->sample($this->context(), self::SAMPLE, null);
    }

    /**
     * The first variant (by product and position) of the sampled products that meets the condition (aliases v, pr, s):
     * its product and SKU.
     *
     * @param list<string> $sample
     *
     * @return array{string, string}
     */
    private function variantOf(array $sample, string $condition): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT v.product_id, v.sku FROM catalog_product_variant v LEFT JOIN pricing_variant_price pr ON pr.variant_id = v.id LEFT JOIN inventory_stock_item s ON s.variant_id = v.id
             WHERE v.product_id = ANY(CAST(? AS uuid[])) AND v.sku IS NOT NULL AND '.$condition.' ORDER BY v.product_id, v.position LIMIT 1',
            ['{'.implode(',', $sample).'}'],
        );
        self::assertIsArray($row, 'a sampled product has a variant that meets '.$condition);

        return [$this->text($row['product_id']), $this->text($row['sku'])];
    }

    /**
     * demo-data:verify with the search index check of the sample (no wait: the documents are written and refreshed before).
     *
     * @param array<string, mixed> $input
     */
    private function check(array $input = []): CommandTester
    {
        return $this->verify($input + ['--only-orders' => true, '--index-sample' => self::SAMPLE, '--index-wait' => 0]);
    }

    private function assertViolation(string $expected): CommandTester
    {
        $tester = $this->check();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString($expected, $this->display($tester));

        return $tester;
    }

    private function display(CommandTester $tester): string
    {
        return preg_replace('/\s+(! )?/', ' ', $tester->getDisplay()) ?? '';
    }

    private function verifier(): SearchIndexVerifier
    {
        $verifier = self::getContainer()->get(SearchIndexVerifier::class);
        self::assertInstanceOf(SearchIndexVerifier::class, $verifier);

        return $verifier;
    }

    private function context(?string $seed = null): RunContext
    {
        $factory = self::getContainer()->get(RunContextFactory::class);
        self::assertInstanceOf(RunContextFactory::class, $factory);

        return $factory->create('small', $seed, null, self::ANCHOR, null);
    }

    private function alias(): string
    {
        $alias = self::getContainer()->getParameter('app.search.alias');
        self::assertIsString($alias);

        return $alias;
    }

    private function client(): \Elastic\Elasticsearch\Client
    {
        $clients = self::getContainer()->get('test.'.ElasticsearchClientFactory::class);
        self::assertInstanceOf(ElasticsearchClientFactory::class, $clients);

        return $clients->create(5.0);
    }
}
