<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Persistence;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionActor;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionModifiedConcurrently;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrinePromotionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * DoctrinePromotionRepository on PostgreSQL (shop_test, rolled back after each test).
 */
final class DoctrinePromotionRepositoryTest extends KernelTestCase
{
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b03';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b11';
    private const string OTHER_CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b12';
    /** The moment the promotions of the test are planned at; their periods are after it. */
    private const string PLANNED_AT = '2030-01-01T00:00:00Z';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private DoctrinePromotionRepository $promotions;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->promotions = new DoctrinePromotionRepository($entityManager);
    }

    public function testANewPromotionIsStoredWithItsVariants(): void
    {
        $promotion = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::B, self::A], PromotionActor::staff('sub-1', 'Anna'));

        $this->promotions->save($promotion);

        $id = $promotion->id()->toString();
        $this->connection->executeStatement("SET LOCAL TIME ZONE 'UTC'");
        self::assertSame(
            [
                'name' => 'Promocja', 'type' => 'catalog', 'benefit_kind' => 'percent', 'benefit_value' => 20, 'category_id' => null, 'minimum_order_gross' => null, 'combines_with_catalog' => false, 'combines_with_cart' => true, 'combines_with_code' => true, 'combines_with_free_delivery' => true, 'starts_at' => '2030-02-01 10:00:00+00', 'ends_at' => '2030-02-11 10:00:00+00',
                'created_at' => '2030-01-01 00:00:00+00', 'created_by_id' => 'sub-1', 'created_by_name' => 'Anna',
                'updated_at' => '2030-01-01 00:00:00+00', 'updated_by_id' => 'sub-1', 'updated_by_name' => 'Anna', 'version' => 1,
            ],
            $this->connection->fetchAssociative('SELECT name, type, benefit_kind, benefit_value, category_id, minimum_order_gross, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, created_by_id, created_by_name, updated_at, updated_by_id, updated_by_name, version FROM pricing_promotion WHERE id = ?', [$id]) ?: null,
        );
        self::assertSame([self::A, self::B], $this->storedVariants($id));
    }

    public function testAStoredPromotionIsReadBackAsItWasSaved(): void
    {
        $promotion = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::B, self::A], null);
        $this->promotions->save($promotion);
        $this->entityManager->clear();

        $found = $this->promotions->find($promotion->id());

        self::assertNotNull($found);
        self::assertSame('Promocja', $found->name());
        self::assertSame(20, $found->benefit()->percentOff()?->value());
        self::assertEquals($promotion->period(), $found->period());
        self::assertSame([self::A, self::B], self::ids($found->variantIds()), 'the variants by id');
        self::assertNull($found->createdBy());
        self::assertNull($found->updatedBy());
        self::assertSame(1, $found->version());
        self::assertSame('2030-01-01T00:00:00+00:00', $found->createdAt()->format(\DATE_ATOM));
        self::assertNull($this->promotions->find(PromotionId::fromString(Uuid::v7()->toRfc4122())));
    }

    public function testARevisedPromotionIsWrittenAtItsNextVersionWithItsVariants(): void
    {
        $promotion = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::A, self::B], null);
        $this->promotions->save($promotion);
        $this->entityManager->clear();
        $stored = $this->promotions->find($promotion->id());
        self::assertNotNull($stored);

        $stored->revise(PromotionType::Catalog, 'Zima', PromotionBenefit::percent(PercentOff::of(30)), new \DateTimeImmutable('2030-02-02T10:00:00Z'), new \DateTimeImmutable('2030-02-12T10:00:00Z'), self::variants(self::C, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), PromotionActor::staff('sub-2', 'Bartek'), new \DateTimeImmutable('2030-01-05T00:00:00Z'));
        $this->promotions->save($stored);

        $id = $promotion->id()->toString();
        self::assertSame(
            ['name' => 'Zima', 'benefit_value' => 30, 'created_by_id' => null, 'updated_by_id' => 'sub-2', 'updated_by_name' => 'Bartek', 'version' => 2],
            $this->connection->fetchAssociative('SELECT name, benefit_value, created_by_id, updated_by_id, updated_by_name, version FROM pricing_promotion WHERE id = ?', [$id]) ?: null,
        );
        self::assertSame([self::B, self::C], $this->storedVariants($id));
    }

    public function testASaveOfAPromotionChangedSinceItWasReadIsAConflict(): void
    {
        $promotion = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::A], null);
        $this->promotions->save($promotion);
        $this->entityManager->clear();
        $stored = $this->promotions->find($promotion->id());
        self::assertNotNull($stored);
        $this->connection->executeStatement('UPDATE pricing_promotion SET version = version + 1 WHERE id = ?', [$promotion->id()->toString()]);

        $stored->revise(PromotionType::Catalog, 'Zima', PromotionBenefit::percent(PercentOff::of(30)), null, new \DateTimeImmutable('2030-02-12T10:00:00Z'), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, new \DateTimeImmutable('2030-01-05T00:00:00Z'));

        $this->expectException(PromotionModifiedConcurrently::class);
        $this->promotions->save($stored);
    }

    public function testADeletedPromotionLeavesNoRows(): void
    {
        $promotion = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::A, self::B], null);
        $this->promotions->save($promotion);
        $this->entityManager->clear();
        $stored = $this->promotions->find($promotion->id());
        self::assertNotNull($stored);

        $this->promotions->delete($stored);

        $id = $promotion->id()->toString();
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion WHERE id = ?', [$id]));
        self::assertSame([], $this->storedVariants($id));
    }

    public function testACategoryPromotionAndACartPromotionAreStoredAndReadBackWithTheirTerms(): void
    {
        $category = Promotion::plan(
            PromotionId::fromString(Uuid::v7()->toRfc4122()), PromotionType::Catalog, 'Kategoria', PromotionBenefit::of(BenefitKind::Amount, 2_500),
            new \DateTimeImmutable('2030-02-01T10:00:00Z'), new \DateTimeImmutable('2030-02-11T10:00:00Z'), [], CategoryId::fromString(self::CATEGORY), null,
            Combinations::of(DiscountType::Catalog, false, false, true, true), null, new \DateTimeImmutable(self::PLANNED_AT),
        );
        $cart = Promotion::plan(
            PromotionId::fromString(Uuid::v7()->toRfc4122()), PromotionType::Cart, 'Dostawa', PromotionBenefit::of(BenefitKind::FreeDelivery, null),
            new \DateTimeImmutable('2030-02-01T10:00:00Z'), new \DateTimeImmutable('2030-02-11T10:00:00Z'), [], null, 30_000,
            Combinations::of(DiscountType::FreeDelivery, true, true, false, true), null, new \DateTimeImmutable(self::PLANNED_AT),
        );
        $this->promotions->save($category);
        $this->promotions->save($cart);
        $this->entityManager->clear();

        $foundCategory = $this->promotions->find($category->id());
        $foundCart = $this->promotions->find($cart->id());

        self::assertNotNull($foundCategory);
        self::assertNotNull($foundCart);
        self::assertSame([self::CATEGORY, 2_500, []], [$foundCategory->categoryId()?->toString(), $foundCategory->benefit()->amountOff(), $foundCategory->variantIds()]);
        self::assertTrue($foundCategory->combinations()->equals($category->combinations()));
        self::assertSame([PromotionType::Cart, BenefitKind::FreeDelivery, null, 30_000], [$foundCart->type(), $foundCart->benefit()->kind(), $foundCart->benefit()->value(), $foundCart->minimumOrderGross()]);
        self::assertTrue($foundCart->combinations()->equals($cart->combinations()));
        self::assertSame(DiscountType::FreeDelivery, $foundCart->combinations()->own());
    }

    public function testOverlappingPromotionsOfACommonVariantAreBothStored(): void
    {
        $first = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::A, self::B], null);
        $second = $this->promotion('2030-02-05T10:00:00Z', '2030-02-15T10:00:00Z', [self::B, self::C], null);

        $this->promotions->save($first);
        $this->promotions->save($second);

        self::assertSame([self::B], array_values(array_intersect($this->storedVariants($first->id()->toString()), $this->storedVariants($second->id()->toString()))));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function moments(): iterable
    {
        yield 'before the start' => ['2030-02-01T09:59:59.999999Z', false];
        yield 'at the start' => ['2030-02-01T10:00:00Z', true];
        yield 'before the end' => ['2030-02-11T09:59:59.999999Z', true];
        yield 'at the end' => ['2030-02-11T10:00:00Z', false];
    }

    #[DataProvider('moments')]
    public function testAVariantIsInAnActivePromotionFromItsStartUntilBeforeItsEnd(string $moment, bool $active): void
    {
        $this->promotions->save($this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::A], null));

        self::assertSame($active, $this->promotions->isInActivePromotion(VariantId::fromString(self::A), [], new \DateTimeImmutable($moment)));
        self::assertFalse($this->promotions->isInActivePromotion(VariantId::fromString(self::B), [], new \DateTimeImmutable($moment)));
    }

    #[DataProvider('moments')]
    public function testAVariantIsInAnActivePromotionOfACategoryOfItsProductOnlyInThePeriod(string $moment, bool $active): void
    {
        $this->promotions->save(Promotion::plan(
            PromotionId::fromString(Uuid::v7()->toRfc4122()), PromotionType::Catalog, 'Kategoria', PromotionBenefit::percent(PercentOff::of(10)),
            new \DateTimeImmutable('2030-02-01T10:00:00Z'), new \DateTimeImmutable('2030-02-11T10:00:00Z'), [], CategoryId::fromString(self::CATEGORY), null,
            Combinations::defaultsFor(DiscountType::Catalog), null, new \DateTimeImmutable(self::PLANNED_AT),
        ));
        $at = new \DateTimeImmutable($moment);

        self::assertSame($active, $this->promotions->isInActivePromotion(VariantId::fromString(self::A), [CategoryId::fromString(self::OTHER_CATEGORY), CategoryId::fromString(self::CATEGORY)], $at));
        self::assertFalse($this->promotions->isInActivePromotion(VariantId::fromString(self::A), [CategoryId::fromString(self::OTHER_CATEGORY)], $at));
        self::assertFalse($this->promotions->isInActivePromotion(VariantId::fromString(self::A), [], $at));
    }

    public function testACartPromotionLocksNoPrice(): void
    {
        $this->promotions->save(Promotion::plan(
            PromotionId::fromString(Uuid::v7()->toRfc4122()), PromotionType::Cart, 'Koszyk', PromotionBenefit::percent(PercentOff::of(10)),
            new \DateTimeImmutable('2030-02-01T10:00:00Z'), new \DateTimeImmutable('2030-02-11T10:00:00Z'), [], null, 10_000,
            Combinations::defaultsFor(DiscountType::Cart), null, new \DateTimeImmutable(self::PLANNED_AT),
        ));

        self::assertFalse($this->promotions->isInActivePromotion(VariantId::fromString(self::A), [CategoryId::fromString(self::CATEGORY)], new \DateTimeImmutable('2030-02-05T00:00:00Z')));
    }

    public function testMigratedSchemaMatchesTheMapping(): void
    {
        $updates = array_values(array_filter(
            new SchemaTool($this->entityManager)->getUpdateSchemaSql($this->entityManager->getMetadataFactory()->getAllMetadata()),
            static fn (string $sql): bool => str_contains($sql, 'pricing_'),
        ));

        self::assertSame([], $updates);
    }

    public function testTheTablesHaveTheirIndexes(): void
    {
        self::assertSame(
            [
                'pricing_promotion_cart_ends_at_idx' => 'CREATE INDEX pricing_promotion_cart_ends_at_idx ON public.pricing_promotion USING btree (ends_at) WHERE ((type)::text = \'cart\'::text)',
                'pricing_promotion_category_ends_at_idx' => 'CREATE INDEX pricing_promotion_category_ends_at_idx ON public.pricing_promotion USING btree (ends_at) WHERE (category_id IS NOT NULL)',
                'pricing_promotion_starts_at_id_idx' => 'CREATE INDEX pricing_promotion_starts_at_id_idx ON public.pricing_promotion USING btree (starts_at DESC, id)',
                'pricing_promotion_variant_variant_id_idx' => 'CREATE INDEX pricing_promotion_variant_variant_id_idx ON public.pricing_promotion_variant USING btree (variant_id)',
            ],
            $this->connection->fetchAllKeyValue("SELECT indexname, indexdef FROM pg_indexes WHERE indexname IN ('pricing_promotion_cart_ends_at_idx', 'pricing_promotion_category_ends_at_idx', 'pricing_promotion_starts_at_id_idx', 'pricing_promotion_variant_variant_id_idx') ORDER BY indexname"),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rowsTheChecksRefuse(): iterable
    {
        $period = "'2030-02-01 10:00:00+00', '2030-02-02 10:00:00+00'";
        yield 'the end at the start' => ["'2030-02-01 10:00:00+00', '2030-02-01 10:00:00+00', 'catalog', 'percent', 20, NULL, NULL"];
        yield 'the end before the start' => ["'2030-02-01 10:00:00+00', '2030-02-01 09:00:00+00', 'catalog', 'percent', 20, NULL, NULL"];
        yield 'no discount' => [$period.", 'catalog', 'percent', 0, NULL, NULL"];
        yield '91 %' => [$period.", 'catalog', 'percent', 91, NULL, NULL"];
        yield 'an amount of 0' => [$period.", 'catalog', 'amount', 0, NULL, NULL"];
        yield 'an amount over 10 000 zł' => [$period.", 'catalog', 'amount', 1000001, NULL, NULL"];
        yield 'a percent without a value' => [$period.", 'catalog', 'percent', NULL, NULL, NULL"];
        yield 'a free delivery of a catalog promotion' => [$period.", 'catalog', 'free_delivery', NULL, NULL, NULL"];
        yield 'a free delivery with a value' => [$period.", 'cart', 'free_delivery', 5, NULL, 1000"];
        yield 'an unknown type' => [$period.", 'other', 'percent', 20, NULL, NULL"];
        yield 'a cart promotion without a minimum' => [$period.", 'cart', 'percent', 20, NULL, NULL"];
        yield 'a cart promotion with a zero minimum' => [$period.", 'cart', 'percent', 20, NULL, 0"];
        yield 'a cart promotion with a category' => [$period.", 'cart', 'percent', 20, gen_random_uuid(), 1000"];
        yield 'a catalog promotion with a minimum' => [$period.", 'catalog', 'percent', 20, NULL, 1000"];
    }

    #[DataProvider('rowsTheChecksRefuse')]
    public function testTheChecksRefuseAnEmptyPeriodAndTermsThatBreakTheRules(string $values): void
    {
        $this->connection->executeStatement('SAVEPOINT bad_row');
        try {
            $this->connection->executeStatement(
                'INSERT INTO pricing_promotion (id, name, starts_at, ends_at, type, benefit_kind, benefit_value, category_id, minimum_order_gross, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, created_at, updated_at, version) VALUES (gen_random_uuid(), \'X\', '.$values.', false, true, true, true, now(), now(), 1)',
            );
            self::fail('The row must be refused.');
        } catch (DriverException $refused) {
            self::assertStringContainsString('check', strtolower($refused->getMessage()));
        } finally {
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT bad_row');
        }
    }

    public function testTheVariantsGoWithTheirPromotion(): void
    {
        $promotion = $this->promotion('2030-02-01T10:00:00Z', '2030-02-11T10:00:00Z', [self::A], null);
        $this->promotions->save($promotion);

        $this->connection->executeStatement('DELETE FROM pricing_promotion WHERE id = ?', [$promotion->id()->toString()]);

        self::assertSame([], $this->storedVariants($promotion->id()->toString()));
    }

    /**
     * @param list<string> $variants
     */
    private function promotion(string $startsAt, string $endsAt, array $variants, ?PromotionActor $actor): Promotion
    {
        return Promotion::plan(
            PromotionId::fromString(Uuid::v7()->toRfc4122()),
            PromotionType::Catalog,
            'Promocja',
            PromotionBenefit::percent(PercentOff::of(20)),
            new \DateTimeImmutable($startsAt),
            new \DateTimeImmutable($endsAt),
            self::variants(...$variants),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            $actor,
            new \DateTimeImmutable(self::PLANNED_AT),
        );
    }

    /**
     * @return list<string>
     */
    private function storedVariants(string $promotionId): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT variant_id FROM pricing_promotion_variant WHERE promotion_id = ? ORDER BY variant_id', [$promotionId]);
    }

    /**
     * @return list<VariantId>
     */
    private static function variants(string ...$ids): array
    {
        return array_values(array_map(VariantId::fromString(...), $ids));
    }

    /**
     * @param list<VariantId> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_map(static fn (VariantId $id): string => $id->toString(), $ids);
    }
}
