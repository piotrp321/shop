<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Promotion;

use App\Pricing\Infrastructure\Persistence\Doctrine\DbalPromotedVariants;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

/**
 * The variants of the promotions active now (the section of the home page) on PostgreSQL, in a transaction rolled back
 * after each test.
 */
final class DbalPromotedVariantsTest extends TestCase
{
    private const string NOW = '2026-11-10T12:00:00Z';

    private Connection $connection;
    private DbalPromotedVariants $variants;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connect();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM pricing_promotion');
        $this->variants = new DbalPromotedVariants($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->connection->close();
        parent::tearDown();
    }

    public function testOnlyThePromotionsActiveNowGiveTheirVariantsTheNewestPromotionFirst(): void
    {
        $this->promotion(1, '2026-11-01 00:00:00+00', '2026-11-20 00:00:00+00', [self::variant(11), self::variant(10)]);
        $this->promotion(2, '2026-11-05 00:00:00+00', '2026-11-20 00:00:00+00', [self::variant(20)]);
        $this->promotion(3, '2026-11-10 12:00:00+00', '2026-11-11 00:00:00+00', [self::variant(30)]);
        $this->promotion(4, '2026-10-01 00:00:00+00', '2026-11-10 12:00:00+00', [self::variant(40)]);
        $this->promotion(5, '2026-11-10 12:00:01+00', '2026-11-12 00:00:00+00', [self::variant(50)]);

        $ids = $this->variants->at(new \DateTimeImmutable(self::NOW), 200);

        // The promotion that starts now first, an ended one (ends now) and a planned one (starts a second later) not at all.
        self::assertSame([self::variant(30), self::variant(20), self::variant(10), self::variant(11)], $ids);
    }

    public function testTheLimitCutsTheListAndNoPromotionGivesNothing(): void
    {
        self::assertSame([], $this->variants->at(new \DateTimeImmutable(self::NOW), 200));

        $this->promotion(1, '2026-11-01 00:00:00+00', '2026-11-20 00:00:00+00', array_map(self::variant(...), range(1, 30)));

        self::assertCount(7, $this->variants->at(new \DateTimeImmutable(self::NOW), 7));
    }

    public function testTheStatementReadsTheNewestPromotionsFromTheIndexAndSortOnlyWithinAPromotion(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version)
             SELECT gen_random_uuid(), 'Promocja ' || n, 'catalog', 'percent', 15, false, true, true, true, CAST('2026-09-01 00:00:00+00' AS timestamptz) + n * interval '1 minute', '2026-12-31 00:00:00+00', '2026-09-01 00:00:00+00', '2026-09-01 00:00:00+00', 2
             FROM generate_series(1, 2000) AS s(n)",
        );
        $this->connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) SELECT id, gen_random_uuid() FROM pricing_promotion');
        $this->connection->executeStatement('ANALYZE pricing_promotion');
        $this->connection->executeStatement('ANALYZE pricing_promotion_variant');
        // The planner of a small test table prefers a scan and a sort; the plan that matters is the one it has without them.
        $this->connection->executeStatement('SET LOCAL enable_seqscan = off');
        $this->connection->executeStatement('SET LOCAL enable_sort = off');

        $plan = implode("\n", array_map(static fn (mixed $line): string => \is_string($line) ? $line : '', $this->connection->fetchFirstColumn(
            'EXPLAIN '.DbalPromotedVariants::SQL,
            ['at' => '2026-11-10 12:00:00.000000+00:00', 'limit' => 200],
            ['limit' => ParameterType::INTEGER],
        )));

        self::assertStringContainsString('pricing_promotion_starts_at_id_idx', $plan);
        // Only the variants of one promotion are sorted (incremental sort over the presorted promotions), never the table.
        self::assertStringContainsString('Presorted Key: p.starts_at, p.id', $plan);
        self::assertDoesNotMatchRegularExpression('/^\s*(->\s+)?Sort\s+\(/m', $plan);
    }

    /**
     * @param list<string> $variants
     */
    private function promotion(int $number, string $startsAt, string $endsAt, array $variants): void
    {
        $id = \sprintf('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c%04d', $number);
        $this->connection->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, ?, 'catalog', 'percent', 15, false, true, true, true, ?, ?, '2026-09-01 00:00:00+00', '2026-09-01 00:00:00+00', 2)",
            [$id, 'Promocja '.$number, $startsAt, $endsAt],
        );
        foreach ($variants as $variant) {
            $this->connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, ?)', [$id, $variant]);
        }
    }

    private static function variant(int $number): string
    {
        return \sprintf('0192f0c4-7c1a-7c4e-9a6e-5a5a00%06d', $number);
    }
}
