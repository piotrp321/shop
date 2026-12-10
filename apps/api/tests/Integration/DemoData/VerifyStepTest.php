<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\Sql;
use App\DemoData\Verify\PricingVerifier;
use App\DemoData\Verify\SeedCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * demo-data:verify on the generated catalog of the profile small and on violations injected into it.
 */
final class VerifyStepTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    public function testItPassesOnTheGeneratedData(): void
    {
        $this->allSteps();

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('consistent', $tester->getDisplay());
    }

    public function testItListsAPublishedProductWithoutAVariant(): void
    {
        $this->allSteps();
        $connection = $this->connection();
        $row = $connection->fetchAssociative("SELECT id, name FROM catalog_product WHERE status = 'published' ORDER BY id LIMIT 1");
        self::assertIsArray($row);
        $connection->executeStatement('DELETE FROM catalog_product_variant WHERE product_id = ?', [$row['id']]);

        $tester = $this->verify();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('A published product has no variant', $tester->getDisplay());
        self::assertStringContainsString(Sql::string($row['name']), $tester->getDisplay());
    }

    public function testADraftWithoutAVariantIsNotAViolation(): void
    {
        $this->allSteps();
        $connection = $this->connection();
        $id = $connection->fetchOne("SELECT id FROM catalog_product WHERE status = 'draft' ORDER BY id LIMIT 1");
        // The prices of the variants go with them (a price without a variant is a violation of its own).
        $connection->executeStatement('DELETE FROM pricing_price_history WHERE variant_id IN (SELECT id FROM catalog_product_variant WHERE product_id = ?)', [$id]);
        $connection->executeStatement('DELETE FROM pricing_variant_price WHERE variant_id IN (SELECT id FROM catalog_product_variant WHERE product_id = ?)', [$id]);
        $connection->executeStatement('DELETE FROM catalog_product_variant WHERE product_id = ?', [$id]);

        self::assertSame(Command::SUCCESS, $this->verify()->getStatusCode());
    }

    public function testItListsAProductCountThatDiffersFromTheProfile(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('DELETE FROM catalog_product WHERE id = (SELECT id FROM catalog_product ORDER BY id LIMIT 1)');

        $tester = $this->verify();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('has 2000 products of the generator, the table has 1999', $tester->getDisplay());
    }

    public function testItListsAVariantWithoutACurrentPrice(): void
    {
        $this->allSteps();
        $row = $this->connection()->fetchAssociative('SELECT v.id, p.name FROM catalog_product_variant v JOIN catalog_product p ON p.id = v.product_id ORDER BY v.id LIMIT 1');
        self::assertIsArray($row);
        $this->connection()->executeStatement('DELETE FROM pricing_variant_price WHERE variant_id = ?', [$row['id']]);

        $tester = $this->verify();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('A variant has no current price', $tester->getDisplay());
        self::assertStringContainsString(Sql::string($row['name']), $tester->getDisplay());
    }

    public function testItListsAVariantWithoutAHistoryEntry(): void
    {
        $this->allSteps();
        $id = $this->connection()->fetchOne('SELECT variant_id FROM pricing_variant_price ORDER BY variant_id LIMIT 1');
        $this->connection()->executeStatement('DELETE FROM pricing_price_history WHERE variant_id = ?', [$id]);

        $tester = $this->verify();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('A variant has no price history entry', $tester->getDisplay());
    }

    public function testItListsACurrentPriceThatIsNotTheLastHistoryEntry(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('UPDATE pricing_variant_price SET gross_amount = gross_amount + 100, net_amount = net_amount + 81, vat_amount = vat_amount + 19 WHERE variant_id = (SELECT variant_id FROM pricing_variant_price ORDER BY variant_id LIMIT 1)');

        $tester = $this->verify();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The current price of a variant is not the last entry of its history', $tester->getDisplay());
    }

    public function testTheSampleConditionDoesNotOverflowOnTheSmallestHash(): void
    {
        // hashtext() can return -2147483648, whose abs() does not fit an integer.
        $smallest = '(-2147483648)::int';
        $connection = $this->connection();

        self::assertSame(1, $this->int($connection->fetchOne('SELECT 1 WHERE '.PricingVerifier::inSample($smallest, 2))));
        self::assertFalse($connection->fetchOne('SELECT 1 WHERE '.PricingVerifier::inSample($smallest, 3)));
        self::assertSame(1, $this->int($connection->fetchOne('SELECT 1 WHERE '.PricingVerifier::inSample('(2147483647)::int', 2147483647))));
    }

    public function testALargeProfileChecksTheLastEntryOfASampleOfTheVariants(): void
    {
        $this->allSteps();
        $connection = $this->connection();
        // --products 600000 makes the sample one variant in two; the counts of the profile then differ, which is not what is looked at.
        $inSample = $connection->fetchOne('SELECT variant_id FROM pricing_variant_price WHERE '.PricingVerifier::inSample('hashtext(variant_id::text)', 2).' ORDER BY variant_id LIMIT 1');
        $outOfSample = $connection->fetchOne('SELECT variant_id FROM pricing_variant_price WHERE NOT '.PricingVerifier::inSample('hashtext(variant_id::text)', 2).' ORDER BY variant_id LIMIT 1');
        $connection->executeStatement('UPDATE pricing_variant_price SET gross_amount = gross_amount + 100, net_amount = net_amount + 81, vat_amount = vat_amount + 19 WHERE variant_id = ?', [$outOfSample]);
        self::assertStringNotContainsString('is not the last entry of its history', $this->verify(['--products' => 600_000])->getDisplay());

        $connection->executeStatement('UPDATE pricing_variant_price SET gross_amount = gross_amount + 100, net_amount = net_amount + 81, vat_amount = vat_amount + 19 WHERE variant_id = ?', [$inSample]);

        self::assertStringContainsString('is not the last entry of its history', $this->verify(['--products' => 600_000])->getDisplay());
    }

    public function testItListsAPriceOfAVariantThatDoesNotExist(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('INSERT INTO pricing_variant_price (variant_id, currency, gross_amount, net_amount, vat_amount, vat_rate_bp, tax_class, version, updated_at) SELECT gen_random_uuid(), currency, gross_amount, net_amount, vat_amount, vat_rate_bp, tax_class, version, updated_at FROM pricing_variant_price LIMIT 1');

        $tester = $this->verify();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('A price belongs to a variant that does not exist', $tester->getDisplay());
    }

    public function testASeedVariantWithoutAnyPriceIsNotAViolation(): void
    {
        $this->allSteps();
        $connection = $this->connection();
        $seedId = new SeedCatalog(\dirname(__DIR__, 3).'/fixtures/catalog.yaml')->ids()[0];
        $category = $connection->fetchOne('SELECT id FROM catalog_category LIMIT 1');
        $connection->executeStatement(
            "INSERT INTO catalog_product (id, name, short_description, tax_class, images, variant_axes, status, primary_category_id, updated_at) VALUES (?, 'x', '', 'standard', '[]', '[]', 'draft', ?, now())",
            [$seedId, $category],
        );
        $connection->executeStatement("INSERT INTO catalog_product_variant (id, product_id, position, option_values, values_key) VALUES (?, ?, 0, '[]', '[]')", [$seedId, $seedId]);

        $tester = $this->verify();

        // The product has the id of a seed product and no price: the price check does not count it as a generated variant.
        self::assertStringNotContainsString('A variant has no current price', $tester->getDisplay());
    }

    public function testAnUnknownProfileIsRefused(): void
    {
        $tester = $this->verify(['--demo-profile' => 'huge']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    public function testTheAnalyzeStepRuns(): void
    {
        $this->allSteps();

        $tester = $this->step('demo-data:analyze', [], false);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('catalog_product', $tester->getDisplay());
    }
}
