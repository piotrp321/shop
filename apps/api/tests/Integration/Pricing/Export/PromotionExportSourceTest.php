<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Export;

use App\Pricing\UI\Http\Export\PromotionExportQuery;
use App\Pricing\UI\Http\Export\PromotionExportSource;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The export of the promotion list (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled back
 * after each test, with no other promotion in the transaction): the keyset on id, the status at the start of the job, and
 * no promotion created after it.
 */
final class PromotionExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-01 12:00:00+00:00';
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6001';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6002';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6003';
    private const string D = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6004';

    private Connection $connection;
    private PromotionExportSource $source;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->connection = $entityManager->getConnection();
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new PromotionExportSource($bus);
        $this->connection->executeStatement('DELETE FROM pricing_promotion');
    }

    public function testTheHeaderAndTheRowsInTheOrderOfTheIdWithTheStatusAtTheStart(): void
    {
        self::assertSame(['nazwa', 'rodzaj', 'obnizka', 'kategoria', 'minimum_zamowienia', 'poczatek', 'koniec', 'status', 'warianty', 'id_promocji'], $this->source->header());
        $this->insert(self::C, 'Zimowa', '2026-12-01 12:00:00+00', '2026-12-10 00:00:00+00', variants: 2, percentOff: 20);
        $this->insert(self::A, '=Black Friday', '2026-11-27 23:00:00+00', '2026-12-01 12:00:00+00', variants: 3);
        $this->insert(self::B, 'Mikołajki', '2026-12-06 00:00:00+00', '2026-12-07 00:00:00+00', variants: 0);

        self::assertSame([
            ['=Black Friday', 'Katalogowa', '15%', null, null, '2026-11-28 00:00:00', '2026-12-01 13:00:00', 'Zakończona', 3, self::A],
            ['Mikołajki', 'Katalogowa', '15%', null, null, '2026-12-06 01:00:00', '2026-12-07 01:00:00', 'Zaplanowana', 0, self::B],
            ['Zimowa', 'Katalogowa', '20%', null, null, '2026-12-01 13:00:00', '2026-12-10 01:00:00', 'Aktywna', 2, self::C],
        ], $this->rows(new PromotionExportQuery(), 1));
    }

    public function testAPromotionCreatedAfterTheStartIsNotExportedAndAChangedOneOnce(): void
    {
        $this->insert(self::A, 'A', '2026-11-01 00:00:00+00', '2026-11-30 00:00:00+00');
        $this->insert(self::B, 'B', '2026-11-01 00:00:00+00', '2026-11-30 00:00:00+00');
        $this->insert(self::C, 'C', '2026-11-01 00:00:00+00', '2026-11-30 00:00:00+00', createdAt: self::STARTED_AT);
        $this->insert(self::D, 'D', '2026-11-01 00:00:00+00', '2026-11-30 00:00:00+00', createdAt: '2026-12-01 12:00:01+00');
        $filters = new PromotionExportQuery();
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame([self::A, self::B], array_column($page->rows, 9));
        self::assertFalse($page->ended);
        // A revision moves the start, the key of the list's order, past the promotions already read.
        $this->connection->update('pricing_promotion', ['name' => 'A2', 'starts_at' => '2026-12-20 00:00:00+00', 'ends_at' => '2026-12-31 00:00:00+00'], ['id' => self::A]);
        $this->connection->update('pricing_promotion', ['name' => 'C2'], ['id' => self::C]);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([['C2', self::C]], array_map(static fn (array $row): array => [$row[0], $row[9]], $rest->rows));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
    }

    public function testTheStatusFilterIsTheStatusAtTheStart(): void
    {
        $this->insert(self::A, 'A', '2026-11-01 00:00:00+00', '2026-12-01 12:00:00+00');
        $this->insert(self::B, 'B', '2026-12-01 12:00:00+00', '2026-12-02 00:00:00+00');
        $this->insert(self::C, 'C', '2026-12-01 12:00:01+00', '2026-12-02 00:00:00+00');

        self::assertSame([self::A], $this->ids(new PromotionExportQuery(status: 'ended')));
        self::assertSame([self::B], $this->ids(new PromotionExportQuery(status: 'active')));
        self::assertSame([self::C], $this->ids(new PromotionExportQuery(status: 'planned')));
    }

    public function testTheNameAndTypeFiltersOfTheListAreAppliedAndDescribed(): void
    {
        $this->insert(self::A, 'Zimowa wyprzedaż', '2026-11-01 00:00:00+00', '2026-12-01 12:00:00+00');
        $this->insert(self::B, 'Wiosna', '2026-11-01 00:00:00+00', '2026-12-31 00:00:00+00');

        self::assertSame([self::A], $this->ids(new PromotionExportQuery(q: ' WYPRZEDAŻ ')));
        self::assertSame([], $this->ids(new PromotionExportQuery(type: 'cart')));
        self::assertSame([self::A, self::B], $this->ids(new PromotionExportQuery(type: 'catalog')));
        self::assertSame(['Rodzaj: Koszykowa', 'Szukaj: zima'], $this->source->describe(new PromotionExportQuery(type: 'cart', q: ' zima ')));
    }

    public function testACartPromotionAndAPromotionOfACategoryHaveTheirKindTheBenefitTheCategoryAndTheMinimum(): void
    {
        $category = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c7001';
        $this->connection->executeStatement(
            "INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES (?, 'Namioty', 'namioty-export', ?, NULL, 0, 1)",
            [$category, '/'.$category.'/'],
        );
        $this->connection->executeStatement(
            "INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, category_id, minimum_order_gross, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES
             (?, 'Kategoria', 'catalog', 'amount', 1550, ?, NULL, false, true, true, true, '2026-12-01 12:00:00+00', '2026-12-10 00:00:00+00', '2026-09-01 00:00:00+00', '2026-09-01 00:00:00+00', 1),
             (?, 'Koszyk', 'cart', 'percent', 10, NULL, 25000, false, false, false, true, '2026-12-01 12:00:00+00', '2026-12-10 00:00:00+00', '2026-09-01 00:00:00+00', '2026-09-01 00:00:00+00', 1),
             (?, 'Dostawa', 'cart', 'free_delivery', NULL, NULL, 10000, false, true, true, true, '2026-12-01 12:00:00+00', '2026-12-10 00:00:00+00', '2026-09-01 00:00:00+00', '2026-09-01 00:00:00+00', 1)",
            [self::A, $category, self::B, self::C],
        );

        $rows = $this->rows(new PromotionExportQuery(), 10);

        self::assertSame(
            [
                ['Kategoria', 'Katalogowa', '15,50 zł', 'Namioty', null, 0, self::A],
                ['Koszyk', 'Koszykowa', '10%', null, '250,00', 0, self::B],
                ['Dostawa', 'Koszykowa', 'Darmowa dostawa', null, '100,00', 0, self::C],
            ],
            array_map(static fn (array $row): array => [$row[0], $row[1], $row[2], $row[3], $row[4], $row[8], $row[9]], $rows),
        );
    }

    public function testTheFiltersHaveTheRulesOfTheListAndAreDescribedInPolish(): void
    {
        $validator = self::getContainer()->get('validator');
        \assert($validator instanceof ValidatorInterface);
        $violations = $validator->validate(new PromotionExportQuery(status: 'paused'));

        self::assertSame(
            [['status', 'Status promocji musi być jednym z: planned, active, ended.']],
            array_map(static fn ($violation): array => [$violation->getPropertyPath(), $violation->getMessage()], iterator_to_array($violations)),
        );
        self::assertSame(['Status: Aktywna'], $this->source->describe(new PromotionExportQuery(status: 'active')));
        self::assertSame([], $this->source->describe(new PromotionExportQuery()));
    }

    /**
     * @return list<mixed> the ids of the promotions of every page, in their order
     */
    private function ids(PromotionExportQuery $filters): array
    {
        return array_column($this->rows($filters, 10), 9);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(PromotionExportQuery $filters, int $limit): array
    {
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);
        $page = $this->source->page($filters, null, $startedAt, max(1, $limit));
        $rows = $page->rows;
        for ($pages = 1; !$page->ended; ++$pages) {
            self::assertLessThan(20, $pages, 'the export ends');
            $page = $this->source->page($filters, $page->cursor, $startedAt, max(1, $limit));
            $rows = [...$rows, ...$page->rows];
        }

        return $rows;
    }

    private function insert(string $id, string $name, string $startsAt, string $endsAt, int $variants = 1, int $percentOff = 15, string $createdAt = '2026-09-01 00:00:00+00'): void
    {
        $this->connection->executeStatement(
            'INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, ?, \'catalog\', \'percent\', ?, false, true, true, true, ?, ?, ?, ?, 1)',
            [$id, $name, $percentOff, $startsAt, $endsAt, $createdAt, $createdAt],
        );
        for ($i = 0; $i < $variants; ++$i) {
            $this->connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, gen_random_uuid())', [$id]);
        }
    }
}
