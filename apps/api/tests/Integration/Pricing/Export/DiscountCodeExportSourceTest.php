<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Export;

use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountCodeUsage;
use App\Pricing\Domain\DiscountCode\DiscountCodeUsageId;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\Domain\DiscountCode\OrderId;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeRepository;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeUsageRepository;
use App\Pricing\UI\Http\Export\DiscountCodeExportQuery;
use App\Pricing\UI\Http\Export\DiscountCodeExportSource;
use App\Tests\Factory\DiscountCodeFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * The export of the discount code list (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled
 * back after each test, with no other code in the transaction): the keyset on id, the filters of the list with the status at
 * the start of the job, and no code created after it.
 */
final class DiscountCodeExportSourceTest extends KernelTestCase
{
    use Factories;

    private const string STARTED_AT = '2030-06-01 12:00:00+00:00';
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c7001';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c7002';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c7003';
    private const string D = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c7004';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private DiscountCodeExportSource $source;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new DiscountCodeExportSource($bus);
        $this->connection->executeStatement('DELETE FROM pricing_discount_code_usage');
        $this->connection->executeStatement('DELETE FROM pricing_discount_code');
    }

    public function testTheHeaderAndTheRowsInTheOrderOfTheIdWithTheStatusAtTheStart(): void
    {
        self::assertSame(['kod', 'rabat', 'minimum', 'poczatek', 'koniec', 'uzycia', 'limit_uzyc', 'status', 'id_kodu'], $this->source->header());
        $amount = $this->stored([
            'id' => self::B, 'code' => 'MINUS50', 'kind' => DiscountKind::Amount, 'value' => 5000, 'minimumOrderGross' => 30005, 'usageLimit' => 10,
            'startsAt' => '2030-05-01T00:00:00Z', 'endsAt' => '2030-06-01T12:00:00Z',
        ]);
        $this->use($amount, 2, 1);
        $this->stored(['id' => self::A, 'code' => 'WITAJ10', 'value' => 10, 'startsAt' => '2030-06-01T12:00:00Z']);
        $this->stored(['id' => self::C, 'code' => 'LATO', 'value' => 5, 'startsAt' => '2030-07-01T00:00:00Z', 'enabled' => false]);
        $this->stored(['id' => self::D, 'code' => 'JESIEN', 'value' => 15, 'startsAt' => '2030-06-01T12:00:01Z']);

        self::assertSame([
            ['WITAJ10', '10%', null, '2030-06-01 14:00:00', null, 0, null, 'Aktywny', self::A],
            ['MINUS50', '50,00', '300,05', '2030-05-01 02:00:00', '2030-06-01 14:00:00', 2, 10, 'Wygasły', self::B],
            ['LATO', '5%', null, '2030-07-01 02:00:00', null, 0, null, 'Wyłączony', self::C],
            ['JESIEN', '15%', null, '2030-06-01 14:00:01', null, 0, null, 'Zaplanowany', self::D],
        ], $this->rows(new DiscountCodeExportQuery(), 3));
    }

    public function testACodeCreatedAfterTheStartIsNotExportedAndAChangedOneOnce(): void
    {
        $this->stored(['id' => self::A, 'code' => 'KOD-A', 'createdAt' => '2030-05-01T00:00:00Z']);
        $this->stored(['id' => self::B, 'code' => 'KOD-B', 'createdAt' => '2030-05-02T00:00:00Z']);
        $this->stored(['id' => self::C, 'code' => 'KOD-C', 'createdAt' => self::STARTED_AT]);
        $this->stored(['id' => self::D, 'code' => 'KOD-D', 'createdAt' => '2030-06-01T12:00:01Z']);
        $filters = new DiscountCodeExportQuery();
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame([self::A, self::B], array_column($page->rows, 8));
        self::assertFalse($page->ended);
        $this->connection->update('pricing_discount_code', ['enabled' => 'false'], ['id' => self::A]);
        $this->connection->update('pricing_discount_code', ['enabled' => 'false'], ['id' => self::C]);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([[self::C, 'Wyłączony']], array_map(static fn (array $row): array => [$row[8], $row[7]], $rest->rows));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
    }

    public function testTheFiltersOfTheListApply(): void
    {
        $this->stored(['id' => self::A, 'code' => 'LATO10', 'startsAt' => '2030-05-01T00:00:00Z']);
        $this->stored(['id' => self::B, 'code' => 'LATO20', 'startsAt' => '2030-07-01T00:00:00Z']);
        $this->stored(['id' => self::C, 'code' => 'ZIMA10', 'startsAt' => '2030-05-01T00:00:00Z', 'enabled' => false]);

        self::assertSame([self::A, self::B], $this->ids(new DiscountCodeExportQuery(q: ' lato ')), 'the prefix in any case, trimmed');
        self::assertSame([self::A], $this->ids(new DiscountCodeExportQuery(status: 'active', q: 'LATO')));
        self::assertSame([self::B], $this->ids(new DiscountCodeExportQuery(status: 'planned')));
        self::assertSame([self::C], $this->ids(new DiscountCodeExportQuery(status: 'disabled')));
        self::assertSame([], $this->ids(new DiscountCodeExportQuery(q: 'LATO_')), 'a character no code has');
    }

    public function testTheFiltersHaveTheRulesOfTheListAndAreDescribedInPolish(): void
    {
        $validator = self::getContainer()->get('validator');
        \assert($validator instanceof ValidatorInterface);
        $violations = $validator->validate(new DiscountCodeExportQuery(status: 'paused', q: str_repeat('A', 33)));

        self::assertSame([
            ['status', 'Status kodu musi być jednym z: disabled, planned, active, expired.'],
            ['q', 'Początek kodu musi mieć od 1 do 32 znaków.'],
        ], array_map(static fn ($violation): array => [$violation->getPropertyPath(), $violation->getMessage()], iterator_to_array($violations)));
        self::assertSame(['Status: Wygasły', 'Szukaj: lato'], $this->source->describe(new DiscountCodeExportQuery(status: 'expired', q: ' lato ')));
        self::assertSame([], $this->source->describe(new DiscountCodeExportQuery()));
    }

    /**
     * @return list<mixed> the ids of the codes of every page, in their order
     */
    private function ids(DiscountCodeExportQuery $filters): array
    {
        return array_column($this->rows($filters, 10), 8);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(DiscountCodeExportQuery $filters, int $limit): array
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

    /**
     * @param array<string, mixed> $attributes created before the start by default
     */
    private function stored(array $attributes): DiscountCode
    {
        $code = DiscountCodeFactory::createOne($attributes + ['createdAt' => '2030-04-01T10:00:00Z']);
        new DoctrineDiscountCodeRepository($this->entityManager)->save($code);

        return $code;
    }

    private function use(DiscountCode $code, int $active, int $released): void
    {
        $usages = new DoctrineDiscountCodeUsageRepository($this->entityManager);
        for ($i = 0; $i < $active + $released; ++$i) {
            $usages->add(DiscountCodeUsage::reconstitute(
                DiscountCodeUsageId::fromString(Uuid::v7()->toRfc4122()),
                $code->id(),
                OrderId::fromString(Uuid::v7()->toRfc4122()),
                new \DateTimeImmutable('2030-05-02T00:00:00Z'),
                $i < $active ? null : new \DateTimeImmutable('2030-05-02T00:35:00Z'),
            ));
        }
    }
}
