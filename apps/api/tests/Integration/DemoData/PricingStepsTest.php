<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductGenerator;
use App\DemoData\Pricing\DiscountCodePlan;
use App\DemoData\Pricing\PriceGenerator;
use App\DemoData\Pricing\PromotionIndex;
use App\DemoData\Pricing\PromotionPlanner;
use App\DemoData\Pricing\PromotionSpec;
use App\DemoData\Profile\Profiles;
use App\Pricing\Domain\DiscountCode\DiscountCodeId;
use App\Pricing\Domain\DiscountCode\DiscountCodeStatus;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionStatus;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Infrastructure\Persistence\Doctrine\DbalPriceHistoryReader;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeRepository;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrinePromotionRepository;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineVariantPriceRepository;
use App\Tests\Support\InMemory\RecordingDomainEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The pricing rows of the generator with the profile small, on shop_test in the transaction of the test: a price with
 * history for every variant (written by the products step), the ended promotions and the historical discount codes, all read back through the
 * repositories of Pricing.
 */
final class PricingStepsTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    private const string NAMESPACE = '8d3b6f1e-5a27-4c90-b1e4-7f02a96c35d8';

    private static function anchor(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::ANCHOR);
    }

    protected function setUp(): void
    {
        foreach (['catalog_product', 'pricing_variant_price', 'pricing_price_history', 'pricing_promotion', 'pricing_discount_code'] as $table) {
            self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table)), 'shop_test has rows in '.$table.' that are not the ones of this test.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('demo-data-smoke')]
    public function testThePriceStepsOfTheSmallProfileEndWithCodeZeroAndFillTheTables(): void
    {
        $this->catalogSteps();

        $this->pricingSteps();

        $connection = $this->connection();
        $variants = $this->int($connection->fetchOne('SELECT count(*) FROM catalog_product_variant'));
        self::assertGreaterThan(5_000, $variants);
        self::assertSame($variants, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_variant_price')));
        self::assertGreaterThanOrEqual($variants, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_price_history')));
        self::assertGreaterThanOrEqual(30, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_promotion')));
        self::assertGreaterThan(0, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_promotion_variant')));
        self::assertGreaterThanOrEqual(12, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_discount_code')));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_discount_code_usage')), 'The orders make the usages.');
    }

    public function testEveryVariantHasExactlyOneCurrentPriceAndAHistoryThatEndsWithIt(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $connection = $this->connection();

        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM catalog_product_variant v WHERE NOT EXISTS (SELECT 1 FROM pricing_variant_price p WHERE p.variant_id = v.id)')));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM catalog_product_variant v WHERE NOT EXISTS (SELECT 1 FROM pricing_price_history h WHERE h.variant_id = v.id)')));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_variant_price p WHERE NOT EXISTS (SELECT 1 FROM catalog_product_variant v WHERE v.id = p.variant_id)')));
        self::assertSame(0, $this->int($connection->fetchOne(
            'SELECT count(*) FROM pricing_variant_price p JOIN LATERAL (SELECT * FROM pricing_price_history h WHERE h.variant_id = p.variant_id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1) l ON true
             WHERE (l.gross_amount, l.net_amount, l.vat_amount, l.vat_rate_bp, l.tax_class, l.currency, l.changed_at) IS DISTINCT FROM (p.gross_amount, p.net_amount, p.vat_amount, p.vat_rate_bp, p.tax_class, p.currency, p.updated_at)',
        )));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM pricing_variant_price p WHERE p.version <> (SELECT count(*) FROM pricing_price_history h WHERE h.variant_id = p.variant_id)')), 'The version counts the writes: the first price and one change.');
    }

    public function testTheRowsAreTheOnesTheGeneratorComputes(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $profiles = Profiles::fromFile(\dirname(__DIR__, 3).'/fixtures/demo-data/profiles.yaml');
        $dictionaries = new Dictionaries(\dirname(__DIR__, 3).'/fixtures/demo-data');
        $products = new ProductGenerator($dictionaries, $profiles->namespace, self::anchor(), 2_000, $profiles->partSize);
        $prices = new PriceGenerator($dictionaries, $profiles->namespace, self::anchor(), 20, new PersonDictionaries(\dirname(__DIR__, 3).'/fixtures/demo-data'));
        $byVariant = PromotionIndex::of(new PromotionPlanner($dictionaries, $products, $profiles->namespace, self::anchor(), 2_000, $profiles->partSize)->plan(), $dictionaries, $profiles->namespace);

        $checked = 0;
        foreach ($products->part(2) as $product) {
            foreach ($prices->forProduct($product, $byVariant) as $position => $timeline) {
                $variantId = $product->variants[$position]->id;
                $rows = $this->connection()->fetchAllAssociative('SELECT id, gross_amount, net_amount, vat_amount, vat_rate_bp, tax_class, source, actor_id, actor_name, extract(epoch FROM changed_at)::int AS at FROM pricing_price_history WHERE variant_id = ? ORDER BY changed_at, id', [$variantId]);
                self::assertCount(\count($timeline->entries()), $rows);
                foreach ($timeline->entries() as $index => $entry) {
                    self::assertSame($entry->id, $rows[$index]['id']);
                    self::assertSame($entry->gross, $this->int($rows[$index]['gross_amount']));
                    self::assertSame($entry->net, $this->int($rows[$index]['net_amount']));
                    self::assertSame($entry->vat, $this->int($rows[$index]['vat_amount']));
                    self::assertSame($entry->source, $rows[$index]['source']);
                    self::assertSame($entry->actorId, $rows[$index]['actor_id']);
                    self::assertSame($entry->actorName, $rows[$index]['actor_name']);
                    self::assertSame($entry->changedAt->getTimestamp(), $this->int($rows[$index]['at']));
                }
                ++$checked;
            }
        }
        self::assertGreaterThan(1_000, $checked);
    }

    public function testPricesReconstituteThroughTheRepositoryAndBreakDownByThePricingRule(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $repository = new DoctrineVariantPriceRepository($entityManager, new RecordingDomainEventPublisher());
        $rates = new PolishVatRates();

        $ids = array_map($this->text(...), $this->connection()->fetchFirstColumn('SELECT variant_id FROM pricing_variant_price ORDER BY variant_id'));
        $found = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($repository->findMany(array_map(VariantId::fromString(...), $chunk)) as $price) {
                $expected = PriceBreakdown::fromGross(GrossPrice::pln($price->breakdown()->gross()->amount()), $rates->rateFor(TaxClass::fromString($price->taxClass()->toString())));
                self::assertTrue($expected->equals($price->breakdown()), $price->id()->toString());
                self::assertTrue($price->isCurrent($rates), $price->id()->toString());
                ++$found;
            }
        }
        self::assertSame(\count($ids), $found);

        $history = new DbalPriceHistoryReader($this->connection())->page(VariantId::fromString($ids[0]), null, 10);
        self::assertNotSame([], $history);
    }

    public function testThePromotionsAndTheCodesReconstituteThroughTheRepositories(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $promotions = new DoctrinePromotionRepository($entityManager);
        $codes = new DoctrineDiscountCodeRepository($entityManager);

        $ids = array_map($this->text(...), $this->connection()->fetchFirstColumn('SELECT id FROM pricing_promotion ORDER BY id'));
        $kinds = [];
        foreach ($ids as $id) {
            $promotion = $promotions->find(PromotionId::fromString($id));
            self::assertNotNull($promotion, $id);
            self::assertSame(PromotionStatus::Ended, $promotion->status(self::anchor()));
            self::assertLessThanOrEqual(1_000, \count($promotion->variantIds()));
            // The scope is the variants, a category (no variant rows) or none (a cart promotion with its minimum).
            if (PromotionType::Cart === $promotion->type()) {
                self::assertSame([], $promotion->variantIds());
                self::assertNull($promotion->categoryId());
                self::assertGreaterThan(0, $promotion->minimumOrderGross());
            } elseif (null !== $promotion->categoryId()) {
                self::assertSame([], $promotion->variantIds());
            } else {
                self::assertNotSame([], $promotion->variantIds());
            }
            $kinds[$promotion->type()->value.'/'.(null === $promotion->categoryId() ? 'variants' : 'category').'/'.$promotion->benefit()->kind()->value] = true;
        }
        foreach (['catalog/variants/percent', 'catalog/variants/amount', 'catalog/category/percent', 'catalog/category/amount', 'cart/variants/percent', 'cart/variants/amount', 'cart/variants/free_delivery'] as $kind) {
            self::assertArrayHasKey($kind, $kinds);
        }

        $codeIds = array_map($this->text(...), $this->connection()->fetchFirstColumn('SELECT id FROM pricing_discount_code ORDER BY id'));
        $plan = new DiscountCodePlan(self::NAMESPACE, self::anchor())->codes();
        self::assertCount(\count($plan), $codeIds);
        // Every code has ended but the last one of the plan, active past the anchor (docs/features/demo-data/spec.md, P8).
        $active = $plan[\count($plan) - 1]->id;
        foreach ($codeIds as $id) {
            $code = $codes->find(DiscountCodeId::fromString($id));
            self::assertNotNull($code, $id);
            self::assertSame($id === $active ? DiscountCodeStatus::Active : DiscountCodeStatus::Expired, $code->status(self::anchor()), $id);
        }
    }

    public function testThePromotionRowsAreThePlanOfThePromotionPlanner(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $profiles = Profiles::fromFile(\dirname(__DIR__, 3).'/fixtures/demo-data/profiles.yaml');
        $dictionaries = new Dictionaries(\dirname(__DIR__, 3).'/fixtures/demo-data');
        $planned = new PromotionPlanner($dictionaries, new ProductGenerator($dictionaries, $profiles->namespace, self::anchor(), 2_000, $profiles->partSize), $profiles->namespace, self::anchor(), 2_000, $profiles->partSize)->plan();

        $plannedIds = array_map(static fn (PromotionSpec $promotion): string => $promotion->id, $planned);
        sort($plannedIds);
        self::assertSame($plannedIds, array_map($this->text(...), $this->connection()->fetchFirstColumn('SELECT id FROM pricing_promotion ORDER BY id')));
        foreach ($planned as $promotion) {
            self::assertSame(
                [$promotion->type->value, $promotion->benefit->kind()->value, $promotion->benefit->value(), $promotion->categoryId, $promotion->minimumOrderGross, $promotion->combinations->catalog, $promotion->combinations->cart, $promotion->combinations->code, $promotion->combinations->freeDelivery],
                $this->promotionRow($promotion->id),
                $promotion->name,
            );
        }
        $first = $planned[0];
        self::assertSame($first->name, $this->connection()->fetchOne('SELECT name FROM pricing_promotion WHERE id = ?', [$first->id]));
        self::assertSame(\count($first->variantIds), $this->int($this->connection()->fetchOne('SELECT count(*) FROM pricing_promotion_variant WHERE promotion_id = ?', [$first->id])));
    }

    /**
     * @return list<mixed> the columns of the promotion in the order of the spec
     */
    private function promotionRow(string $id): array
    {
        $row = $this->connection()->fetchAssociative('SELECT type, benefit_kind, benefit_value, category_id, minimum_order_gross, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery FROM pricing_promotion WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return [$row['type'], $row['benefit_kind'], null === $row['benefit_value'] ? null : $this->int($row['benefit_value']), $row['category_id'], null === $row['minimum_order_gross'] ? null : $this->int($row['minimum_order_gross']), $row['combines_with_catalog'], $row['combines_with_cart'], $row['combines_with_code'], $row['combines_with_free_delivery']];
    }

    public function testTwoRunsWithTheSameAnchorGiveTheSameRowsInThePricingTables(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $first = $this->pricingChecksums();
        self::assertNotContains('empty', $first);

        $this->emptyCatalog();
        $this->emptyPricing();
        $this->catalogSteps();
        $this->pricingSteps();

        self::assertSame($first, $this->pricingChecksums());
    }

    public function testAnotherAnchorMovesTheTimes(): void
    {
        $this->catalogSteps();
        $this->pricingSteps();
        $first = $this->text($this->connection()->fetchOne('SELECT max(changed_at) FROM pricing_price_history'));

        $this->emptyCatalog();
        $this->emptyPricing();
        $this->succeeds('demo-data:categories', ['--anchor' => '2026-12-17T00:00:00Z']);
        $this->succeeds('demo-data:products', ['--anchor' => '2026-12-17T00:00:00Z']);
        $this->succeeds('demo-data:promotions', ['--anchor' => '2026-12-17T00:00:00Z']);

        self::assertNotSame($first, $this->text($this->connection()->fetchOne('SELECT max(changed_at) FROM pricing_price_history')));
    }

    private function emptyPricing(): void
    {
        $this->connection()->executeStatement('TRUNCATE pricing_variant_price, pricing_price_history, pricing_promotion_variant, pricing_promotion, pricing_discount_code_usage, pricing_discount_code');
    }

    /**
     * @return array<string, string>
     */
    private function pricingChecksums(): array
    {
        $sums = [];
        $orders = ['pricing_variant_price' => 't.variant_id', 'pricing_price_history' => 't.id', 'pricing_promotion' => 't.id', 'pricing_promotion_variant' => 't.promotion_id, t.variant_id', 'pricing_discount_code' => 't.id'];
        foreach ($orders as $table => $order) {
            $sums[$table] = $this->text($this->connection()->fetchOne(\sprintf("SELECT coalesce(md5(string_agg(t::text, '|' ORDER BY %s)), 'empty') FROM %s t", $order, $table)));
        }

        return $sums;
    }
}
