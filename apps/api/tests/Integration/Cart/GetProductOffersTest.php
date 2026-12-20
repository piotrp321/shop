<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cart;

use App\Cart\Application\Query\GetProductOffers;
use App\Cart\Application\View\ProductOfferView;
use App\Cart\Application\View\VariantOfferView;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\PriceHistoryRecordFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\StatementCounter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GetProductOffers on the query bus with the real Catalog, Pricing and Inventory (shop_test, rolled back after each
 * test): a full page of 48 products with 100 variants each costs a constant number of queries, and a promotion of a
 * category costs no read of the variants beyond Catalog's own.
 */
final class GetProductOffersTest extends KernelTestCase
{
    use Factories;

    public function testAFullPageOf48ProductsOf100VariantsIsSixQueriesWithTheOmnibusPrice(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $products = [];
        $promoted = null;
        for ($p = 0; $p < GetProductOffers::MAX_PRODUCTS; ++$p) {
            $variants = array_map(static fn (int $n): array => ['id' => (string) Uuid::v4(), 'values' => ['rozmiar '.$n]], range(1, 100));
            $product = ProductFactory::createOne(['mainCategory' => $category, 'variantAxes' => ['Rozmiar'], 'variants' => $variants]);
            new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
            $products[] = $product->id()->toString();
            if (0 === $p) {
                VariantPriceRecordFactory::store($entityManager, ['variantId' => $variants[99]['id'], 'gross' => 4_900]);
                StockFixture::stock($entityManager->getConnection(), 8, variantId: $variants[99]['id']);
                $promoted = $variants[99]['id'];
            }
        }
        $promotion = (string) Uuid::v7();
        $entityManager->getConnection()->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, 'Promocja', 'catalog', 'percent', 10, false, true, true, true, date_trunc('second', NOW()) - INTERVAL '1 hour', date_trunc('second', NOW()) + INTERVAL '1 day', NOW(), NOW(), 1)",
            [$promotion],
        );
        $entityManager->getConnection()->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, ?)', [$promotion, $promoted]);
        $entityManager->clear();
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $before = $counter->count();

        $offers = $bus->dispatch(new GetProductOffers($products, withLowestPriorPrice: true))->last(HandledStamp::class)?->getResult();

        self::assertSame(8, $counter->count() - $before, 'variants, prices, active promotions (of the variants and of the categories), the history and the earlier promotions (of the variants and of the categories) of the Omnibus price, and stock: one query each');
        self::assertIsArray($offers);
        self::assertCount(48, $offers);
        self::assertContainsOnlyInstancesOf(ProductOfferView::class, $offers);
        self::assertSame(4_410, $offers[0]->fromGross);
        self::assertSame('in_stock', $offers[0]->level);
        self::assertCount(100, $offers[0]->variants);
        self::assertNull($offers[1]->fromGross);
    }

    /**
     * A promotion of a parent category reaches a product by its main category (a child) and one by an additional
     * category, now and in the Omnibus price (an earlier promotion of the same category, R7); Pricing reads the
     * categories by the products Catalog already gave, never the variants again, and the Omnibus price reads no
     * categories of its own.
     */
    public function testAPromotionOfACategoryGivesThePriceAndTheOmnibusPriceWithoutReadingTheVariantsAgain(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $parent = CategoryFactory::createOne();
        $categories->save($parent);
        $child = CategoryFactory::createOne(['parent' => $parent]);
        $categories->save($child);
        $other = CategoryFactory::createOne();
        $categories->save($other);
        $now = new \DateTimeImmutable()->setTimezone(new \DateTimeZone('UTC'));
        $byMain = $this->product($entityManager, $child, [], 12_000, $now, 8);
        $byAdditional = $this->product($entityManager, $other, [$child], 20_000, $now, null);
        $outside = $this->product($entityManager, $other, [], 30_000, $now, 3);
        $this->categoryPromotion($entityManager, $parent->id()->toString(), 20, $now->modify('-1 day'), $now->modify('+1 day'));
        $this->categoryPromotion($entityManager, $parent->id()->toString(), 10, $now->modify('-20 days'), $now->modify('-15 days'));
        $entityManager->clear();
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $before = $counter->count();
        $counter->record();

        $offers = $bus->dispatch(new GetProductOffers([$byMain['product'], $byAdditional['product'], $outside['product']], withLowestPriorPrice: true))->last(HandledStamp::class)?->getResult();

        $statements = $counter->recorded();
        self::assertSame(13, $counter->count() - $before, "variants, prices, active promotions of the variants and of the categories, the categories of the products, the history and the earlier promotions of the variants and of the categories, the membership journal (four) and stock:\n".implode("\n", $statements));
        self::assertSame([], array_values(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'FROM catalog_product_variant WHERE id = ANY'))), 'no read of the variants by id: Pricing gets their products from the offers');
        self::assertCount(1, array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'FROM catalog_product_category pc JOIN catalog_category c')), 'one read of the categories, for the active promotions');
        self::assertIsArray($offers);
        self::assertContainsOnlyInstancesOf(ProductOfferView::class, $offers);
        [$main, $additional, $plain] = array_map(static fn (ProductOfferView $offer): VariantOfferView => $offer->variants[0], $offers);
        self::assertSame([9_600, 12_000, 10_800, true, 'in_stock'], [$main->gross, $main->regularGross, $main->promotion?->lowestPriorGross, $main->purchasable, $main->level]);
        self::assertSame([16_000, 20_000, 18_000, false, 'out_of_stock'], [$additional->gross, $additional->regularGross, $additional->promotion?->lowestPriorGross, $additional->purchasable, $additional->level]);
        self::assertSame([30_000, 30_000, null, true, 'low_stock'], [$plain->gross, $plain->regularGross, $plain->promotion, $plain->purchasable, $plain->level]);
        self::assertSame([9_600, 10_800], [$offers[0]->fromGross, $offers[0]->fromPromotion?->lowestPriorGross]);
        self::assertSame([null, 30_000], [$offers[1]->fromGross, $offers[2]->fromGross], 'the "from" price only of a purchasable variant');
    }

    /**
     * One variant priced at $gross for the last 60 days, with $stock units (null: no stock row).
     *
     * @param list<Category> $additional
     *
     * @return array{product: string, variant: string}
     */
    private function product(EntityManagerInterface $entityManager, Category $main, array $additional, int $gross, \DateTimeImmutable $now, ?int $stock): array
    {
        $variant = (string) Uuid::v4();
        $product = ProductFactory::createOne(['mainCategory' => $main, 'additionalCategories' => $additional, 'variants' => [['id' => $variant, 'values' => []]]]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
        VariantPriceRecordFactory::store($entityManager, ['variantId' => $variant, 'gross' => $gross]);
        PriceHistoryRecordFactory::store($entityManager, ['variantId' => $variant, 'changedAt' => PromotionPeriod::wholeSecond($now->modify('-60 days')), 'grossAmount' => $gross]);
        if (null !== $stock) {
            StockFixture::stock($entityManager->getConnection(), $stock, variantId: $variant);
        }

        return ['product' => $product->id()->toString(), 'variant' => $variant];
    }

    private function categoryPromotion(EntityManagerInterface $entityManager, string $categoryId, int $percentOff, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): void
    {
        $entityManager->getConnection()->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, category_id, starts_at, ends_at, created_at, updated_at, version) VALUES (?, 'Kategoria', 'catalog', 'percent', ?, false, true, true, true, ?, ?, ?, NOW(), NOW(), 1)",
            [(string) Uuid::v7(), $percentOff, $categoryId, PromotionPeriod::wholeSecond($startsAt)->format('Y-m-d H:i:sP'), PromotionPeriod::wholeSecond($endsAt)->format('Y-m-d H:i:sP')],
        );
    }
}
