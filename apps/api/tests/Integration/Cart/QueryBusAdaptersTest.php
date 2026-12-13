<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cart;

use App\Cart\Application\Port\CartDeliveryOption;
use App\Cart\Application\Port\CartPrice;
use App\Cart\Application\Port\CartQuoteLine;
use App\Cart\Application\Port\CartQuoteResult;
use App\Cart\Application\Port\ProductVariants;
use App\Cart\Application\Port\QuotedCartLine;
use App\Cart\Application\Port\VariantAvailability;
use App\Cart\Application\Port\VariantLabel;
use App\Cart\Application\Port\VariantSummary;
use App\Cart\Application\View\AppliedCartDiscount;
use App\Cart\Application\View\RejectedCartDiscount;
use App\Cart\Domain\Currency;
use App\Cart\Domain\Money;
use App\Cart\Domain\ProductId;
use App\Cart\Domain\StockLevel;
use App\Cart\Domain\VariantId;
use App\Cart\Domain\VariantPromotion;
use App\Cart\Infrastructure\Catalog\QueryBusProductCatalog;
use App\Cart\Infrastructure\Delivery\QueryBusCartDelivery;
use App\Cart\Infrastructure\Inventory\QueryBusStockAvailability;
use App\Cart\Infrastructure\Pricing\QueryBusCartPrices;
use App\Cart\Infrastructure\Pricing\QueryBusCartQuote;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\DiscountCodeFactory;
use App\Tests\Factory\PriceHistoryRecordFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\StatementCounter;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * Cart's ports answered by Catalog, Pricing and Inventory through their queries on the query bus, on shop_test
 * (rolled back after each test).
 */
final class QueryBusAdaptersTest extends KernelTestCase
{
    use Factories;

    private MessageBusInterface $queryBus;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $this->queryBus = $bus;
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
    }

    public function testTheCatalogGivesNamesLabelsAndListingImagesOfKnownVariantsOnly(): void
    {
        [$productId, [$black, $red]] = $this->product([(string) Uuid::v7(), (string) Uuid::v7()], 'Buty Puls', ['Biegaczka']);

        $summaries = new QueryBusProductCatalog($this->queryBus)->summaries([VariantId::fromString((string) Uuid::v7()), VariantId::fromString($red), VariantId::fromString($black)]);

        self::assertSame([$red, $black], array_map(static fn (VariantSummary $s): string => $s->variantId->toString(), $summaries));
        self::assertSame([$productId, $productId], array_map(static fn (VariantSummary $s): string => $s->productId->toString(), $summaries));
        self::assertSame(['kolor 1', 'kolor 0'], array_map(static fn (VariantSummary $s): string => $s->label, $summaries));
        self::assertSame('Buty Puls', $summaries[0]->name);
        self::assertSame('Biegaczka', $summaries[0]->image?->alt);
        self::assertSame('listing', $summaries[0]->image->size);
        self::assertSame([256, 384, 512, 768], array_column($summaries[0]->image->variants['webp'] ?? [], 'width'));
    }

    public function testTheCatalogGivesTheAxesAndVariantsOfKnownProductsOnly(): void
    {
        [$colours, [$black, $red]] = $this->product([(string) Uuid::v7(), (string) Uuid::v7()]);
        [$plain, [$default]] = $this->product([(string) Uuid::v7()]);

        $lists = new QueryBusProductCatalog($this->queryBus)->variantsOf([ProductId::fromString($plain), ProductId::fromString((string) Uuid::v7()), ProductId::fromString($colours)]);

        self::assertEquals([
            new ProductVariants(ProductId::fromString($plain), [], [new VariantLabel(VariantId::fromString($default), '')]),
            new ProductVariants(ProductId::fromString($colours), ['Kolor'], [new VariantLabel(VariantId::fromString($black), 'kolor 0'), new VariantLabel(VariantId::fromString($red), 'kolor 1')]),
        ], $lists);
    }

    public function testPricingGivesTheCurrentGrossPriceOfEveryVariant(): void
    {
        [$productId, [$black, $red, $outdated]] = $this->product([(string) Uuid::v7(), (string) Uuid::v7(), (string) Uuid::v7()]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $black, 'gross' => 19_999]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $red, 'gross' => 21_000]);
        // A price at a rate that is no longer the rate of its class is no current price.
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $outdated, 'gross' => 5_000, 'vatRateBp' => 800]);

        $prices = new QueryBusCartPrices($this->queryBus)->current(array_map(
            static fn (string $id): VariantId => VariantId::fromString($id),
            [$red, $outdated, $productId, $black, (string) Uuid::v7()],
        ));

        self::assertSame([[$red, 21_000], [$black, 19_999]], array_map(static fn (CartPrice $p): array => [$p->variantId->toString(), $p->gross->amount()], $prices));
    }

    public function testPricingGivesTheEffectivePriceTheCatalogPriceAndThePromotionWithTheOmnibusPriceOnlyWhenAsked(): void
    {
        [, [$promoted, $regular]] = $this->product([(string) Uuid::v7(), (string) Uuid::v7()]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $promoted, 'gross' => 10_000]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $regular, 'gross' => 4_990]);
        $now = new \DateTimeImmutable('@'.time());
        PriceHistoryRecordFactory::store($this->entityManager, ['variantId' => $promoted, 'changedAt' => $now->modify('-40 days'), 'grossAmount' => 9_500]);
        PriceHistoryRecordFactory::store($this->entityManager, ['variantId' => $promoted, 'changedAt' => $now->modify('-10 days'), 'grossAmount' => 10_000]);
        $endsAt = $now->modify('+1 day');
        $connection = $this->entityManager->getConnection();
        $promotion = (string) Uuid::v7();
        $connection->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, 'Promocja', 'catalog', 'percent', 10, false, true, true, true, ?, ?, NOW(), NOW(), 1)",
            [$promotion, $now->modify('-1 hour')->format(\DATE_ATOM), $endsAt->format(\DATE_ATOM)],
        );
        $connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, ?)', [$promotion, $promoted]);
        $ids = [VariantId::fromString($promoted), VariantId::fromString($regular)];
        $prices = new QueryBusCartPrices($this->queryBus);

        $withOmnibus = $prices->current($ids, withLowestPriorPrice: true);
        $without = $prices->current($ids);

        self::assertEquals([
            new CartPrice($ids[0], Money::of(9_000, Currency::PLN), Money::of(10_000, Currency::PLN), new VariantPromotion($endsAt, Money::of(9_500, Currency::PLN))),
            new CartPrice($ids[1], Money::of(4_990, Currency::PLN), Money::of(4_990, Currency::PLN), null),
        ], $withOmnibus);
        // Without the Omnibus price the lowered price is not presented as lowered (R8).
        self::assertNull($without[0]->promotion);
        self::assertSame(9_000, $without[0]->gross->amount());
    }

    public function testPricingQuotesTheLinesWithTheCodeAppliedAndLeavesOutALineWithoutAPrice(): void
    {
        [, [$black, $red]] = $this->product([(string) Uuid::v7(), (string) Uuid::v7()]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $black, 'gross' => 19_999]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $red, 'gross' => 21_000]);
        new DoctrineDiscountCodeRepository($this->entityManager)->save(DiscountCodeFactory::createOne(['code' => 'KOSZYK10', 'value' => 10]));
        $unknown = (string) Uuid::v7();

        $quote = new QueryBusCartQuote($this->queryBus)->quote(
            [new CartQuoteLine(VariantId::fromString($red), 2), new CartQuoteLine(VariantId::fromString($unknown), 1), new CartQuoteLine(VariantId::fromString($black), 1)],
            ' koszyk10 ',
        );

        // S = 61 999, D = floor(6199,9) = 6199.
        self::assertEquals(new CartQuoteResult(
            [
                $red => new QuotedCartLine(Money::of(21_000, Currency::PLN), Money::of(42_000, Currency::PLN)),
                $black => new QuotedCartLine(Money::of(19_999, Currency::PLN), Money::of(19_999, Currency::PLN)),
            ],
            Money::of(61_999, Currency::PLN),
            Money::of(6_199, Currency::PLN),
            Money::of(55_800, Currency::PLN),
            new AppliedCartDiscount('KOSZYK10', 6_199, 'percent', 10),
        ), $quote);
    }

    public function testPricingRejectsACodeWithItsReasonAndPolishDetail(): void
    {
        [, [$variant]] = $this->product([(string) Uuid::v7()]);
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $variant, 'gross' => 10_000]);
        new DoctrineDiscountCodeRepository($this->entityManager)->save(DiscountCodeFactory::createOne(['code' => 'MINUS50K', 'kind' => DiscountKind::Amount, 'value' => 5_000, 'minimumOrderGross' => 30_000]));
        $quote = new QueryBusCartQuote($this->queryBus);
        $lines = [new CartQuoteLine(VariantId::fromString($variant), 1)];

        self::assertEquals(new RejectedCartDiscount('MINUS50K', 'below_minimum', 'Ten kod działa przy zamówieniu od 300,00 zł.', 30_000), $quote->quote($lines, 'minus50k')->discount);
        self::assertEquals(new RejectedCartDiscount('NIEMA', 'invalid', 'Ten kod jest nieprawidłowy albo nieaktywny.', null), $quote->quote($lines, 'niema')->discount);
        self::assertNull($quote->quote($lines, '  ')->discount);
        self::assertSame(10_000, $quote->quote($lines, 'minus50k')->gross->amount());
    }

    public function testInventoryGivesTheAvailableUnitsAndTheLevelOfEveryVariant(): void
    {
        $connection = $this->entityManager->getConnection();
        [, [$many, $few, $none]] = $this->product([(string) Uuid::v7(), (string) Uuid::v7(), (string) Uuid::v7()]);
        StockFixture::stock($connection, 10, 3, variantId: $many);
        StockFixture::stock($connection, 2, variantId: $few);
        StockFixture::stock($connection, 0, variantId: $none);
        $unknown = (string) Uuid::v7();

        $levels = new QueryBusStockAvailability($this->queryBus)->of(array_map(
            static fn (string $id): VariantId => VariantId::fromString($id),
            [$many, $few, $none, $unknown],
        ));

        self::assertEquals([
            new VariantAvailability(VariantId::fromString($many), 7, StockLevel::InStock),
            new VariantAvailability(VariantId::fromString($few), 2, StockLevel::LowStock),
            new VariantAvailability(VariantId::fromString($none), 0, StockLevel::OutOfStock),
            new VariantAvailability(VariantId::fromString($unknown), 0, StockLevel::OutOfStock),
        ], $levels);
    }

    public function testDeliveryGivesTheActiveMethodsWithTheirPriceAndThresholdWithoutTheTrackingTemplate(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DELETE FROM delivery_method');
        $insert = 'INSERT INTO delivery_method (id, name, description, price_gross, free_from_gross, active, position, tracking_url_template, created_at, updated_at, version) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)';
        $kurier = (string) Uuid::v7();
        $connection->executeStatement($insert, [$kurier, 'Kurier', 'W 2 dni', 1_999, 29_900, true, 10, 'https://sledzenie.example.com/{numer}'], [5 => ParameterType::BOOLEAN]);
        $connection->executeStatement($insert, [(string) Uuid::v7(), 'Wyłączona', '', 500, null, false, 5, null], [5 => ParameterType::BOOLEAN]);

        $delivery = new QueryBusCartDelivery($this->queryBus);

        self::assertEquals([new CartDeliveryOption($kurier, 'Kurier', 'W 2 dni', 1_999, 29_900)], $delivery->methods());
        $connection->executeStatement('DELETE FROM delivery_method');
        self::assertSame([], $delivery->methods());
    }

    public function testNoIdAsksNoQuery(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $before = $counter->count();

        self::assertSame([], new QueryBusProductCatalog($this->queryBus)->summaries([]));
        self::assertSame([], new QueryBusProductCatalog($this->queryBus)->variantsOf([]));
        self::assertSame([], new QueryBusCartPrices($this->queryBus)->current([]));
        self::assertSame([], new QueryBusStockAvailability($this->queryBus)->of([]));

        self::assertSame($before, $counter->count());
    }

    /**
     * @param list<string> $variantIds one id for the default variant, more for variants of a colour axis
     * @param list<string> $imageAlts
     *
     * @return array{string, list<string>} the id of the product and the ids of its variants
     */
    private function product(array $variantIds, string $name = 'Produkt', array $imageAlts = []): array
    {
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($category);
        $variants = 1 === \count($variantIds)
            ? ['variantAxes' => [], 'variants' => [['id' => $variantIds[0], 'values' => []]]]
            : ['variantAxes' => ['Kolor'], 'variants' => array_map(static fn (string $id, int $n): array => ['id' => $id, 'values' => ['kolor '.$n]], $variantIds, array_keys($variantIds))];
        $product = ProductFactory::createOne(['mainCategory' => $category, 'name' => $name, 'imageAlts' => $imageAlts, ...$variants]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return [$product->id()->toString(), $variantIds];
    }
}
