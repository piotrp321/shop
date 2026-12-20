<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Import;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\UI\Http\Import\StockImportApplier;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Integration\Inventory\StockFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The CSV import of stock (docs/features/csv-transfer/spec.md, I8, I3, I10, I12) on shop_test (rolled back after each
 * test): the rows are checked and applied with the real queries and CorrectStock.
 */
final class StockImportApplierTest extends KernelTestCase
{
    use Factories;

    private const string IMPORT_ID = '0193b111-2222-7333-8444-555566667777';
    private const string OTHER_WAREHOUSE = '0193b000-0000-7000-8000-0000000000aa';

    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private StockImportApplier $applier;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $queryBus = self::getContainer()->get('query.bus');
        $commandBus = self::getContainer()->get('command.bus');
        \assert($queryBus instanceof MessageBusInterface && $commandBus instanceof MessageBusInterface);
        $this->applier = new StockImportApplier($queryBus, $commandBus);
        $this->connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'KRAKOW', 'Kraków', 2, 1)", [self::OTHER_WAREHOUSE]);
    }

    public function testTheTypeNamesItsColumnsAndTheTemplatePassesTheRules(): void
    {
        self::assertSame(['stock', 'stany', PermissionCatalog::INVENTORY_STOCK_IMPORT], [$this->applier->type(), $this->applier->fileName(), $this->applier->attribute()]);
        self::assertSame(['sku', 'magazyn', 'stan_fizyczny'], $this->applier->required());
        self::assertSame(['produkt', 'wariant', 'id_wariantu'], $this->applier->descriptive());
        [, $example] = $this->applier->template();
        $this->variant('KOSZULKA-CZARNA-M', 10);

        self::assertSame([], $this->applier->check([self::unit(2, array_combine($this->applier->required(), $example))])[0]->errors);
    }

    /**
     * @return iterable<string, array{array<string, string>, int, string, string}> the cells, the row, the column and the message
     */
    public static function invalidRows(): iterable
    {
        yield 'no SKU' => [['sku' => '', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5'], 2, 'sku', 'SKU jest wymagane.'];
        yield 'a SKU of no rule' => [['sku' => 'zły sku!', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5'], 2, 'sku', 'SKU może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.'];
        yield 'an unknown SKU' => [['sku' => 'NIE-MA', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5'], 2, 'sku', 'Nie ma wariantu o tym SKU.'];
        yield 'no warehouse' => [['sku' => 'IMP-A', 'magazyn' => ' ', 'stan_fizyczny' => '5'], 2, 'magazyn', 'Kod magazynu jest wymagany.'];
        yield 'an unknown warehouse' => [['sku' => 'IMP-A', 'magazyn' => 'NIE-MA', 'stan_fizyczny' => '5'], 2, 'magazyn', 'Nie ma magazynu o tym kodzie.'];
        yield 'a code of no rule' => [['sku' => 'IMP-A', 'magazyn' => 'zły kod!', 'stan_fizyczny' => '5'], 2, 'magazyn', 'Nie ma magazynu o tym kodzie.'];
        yield 'no units' => [['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => ''], 2, 'stan_fizyczny', 'Stan fizyczny jest wymagany.'];
        yield 'negative units' => [['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '-1'], 2, 'stan_fizyczny', 'Stan fizyczny musi być liczbą całkowitą od 0 do 1 000 000.'];
        yield 'fractional units' => [['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '1,5'], 2, 'stan_fizyczny', 'Stan fizyczny musi być liczbą całkowitą od 0 do 1 000 000.'];
        yield 'units that are not a number' => [['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5 szt.'], 2, 'stan_fizyczny', 'Stan fizyczny musi być liczbą całkowitą od 0 do 1 000 000.'];
        yield 'units above the limit' => [['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '1000001'], 2, 'stan_fizyczny', 'Stan fizyczny musi być liczbą całkowitą od 0 do 1 000 000.'];
    }

    /**
     * @param array<string, string> $cells
     */
    #[DataProvider('invalidRows')]
    public function testARowThatBreaksARuleIsAnErrorOfItsColumnInPolishInTheCheckAndTheApplication(array $cells, int $row, string $column, string $message): void
    {
        $this->variant('IMP-A', 10);
        $unit = self::unit($row, $cells);
        $expected = [new ImportRowError($row, $column, $message)];

        self::assertEquals($expected, $this->applier->check([$unit])[0]->errors);
        try {
            $this->applier->apply($unit, self::author());
            self::fail('An invalid row was applied.');
        } catch (ImportUnitRejected $rejected) {
            self::assertEquals($expected, $rejected->errors);
            self::assertFalse($rejected->retryable);
        }
    }

    public function testACountBelowTheReservedUnitsIsAnErrorOfTheUnitsInTheCheckAndTheApplication(): void
    {
        $variantId = $this->variant('IMP-R', 10, reserved: 6);
        $unit = self::unit(3, ['sku' => 'IMP-R', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5']);
        $expected = [new ImportRowError(3, 'stan_fizyczny', 'Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (6 szt.).')];

        self::assertEquals($expected, $this->applier->check([$unit])[0]->errors);
        try {
            $this->applier->apply($unit, self::author());
            self::fail('A count below the reserved units was applied.');
        } catch (ImportUnitRejected $rejected) {
            self::assertEquals($expected, $rejected->errors);
        }
        self::assertSame([10, 1], $this->stored($variantId), 'nothing changed');
        // Exactly the reserved units is allowed.
        self::assertSame(ImportOutcome::Changed, $this->applier->check([self::unit(5, ['sku' => 'IMP-R', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '6'])])[0]->outcome);
    }

    public function testACountOfTheWarehouseIsACorrectionByTheAuthorWithTheJobInTheNote(): void
    {
        $variantId = $this->variant('IMP-C', 10);

        $check = $this->applier->check([self::unit(2, ['sku' => 'imp-c', 'magazyn' => 'glowny', 'stan_fizyczny' => ' 7 '])])[0];
        self::assertSame([ImportOutcome::Changed, []], [$check->outcome, $check->errors]);
        self::assertSame([10, 1], $this->stored($variantId), 'the check changes nothing');

        $outcome = $this->applier->apply(self::unit(2, ['sku' => 'IMP-C', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '7', 'produkt' => 'Koszulka', 'wariant' => 'M', 'id_wariantu' => $variantId]), self::author());

        self::assertSame(ImportOutcome::Changed, $outcome);
        self::assertSame([7, 2], $this->stored($variantId));
        self::assertSame(
            [['type' => 'correction', 'physical_delta' => -3, 'physical_after' => 7, 'reason' => 'inventory_count', 'note' => 'Import CSV '.self::IMPORT_ID, 'source' => 'staff', 'actor_id' => 'kc-staff', 'actor_name' => 'Ewa', 'warehouse_id' => Warehouse::MAIN_ID]],
            $this->corrections($variantId),
        );
    }

    public function testACountOfAnotherWarehouseAndOfAVariantWithoutAStockChangeOnlyThatWarehouse(): void
    {
        $stocked = $this->variant('IMP-W', 10);
        $empty = $this->variant('IMP-E');

        $this->applier->apply(self::unit(2, ['sku' => 'IMP-W', 'magazyn' => 'KRAKOW', 'stan_fizyczny' => '4']), self::author());
        $this->applier->apply(self::unit(3, ['sku' => 'IMP-E', 'magazyn' => 'KRAKOW', 'stan_fizyczny' => '9']), self::author());

        self::assertSame([14, 2], $this->stored($stocked));
        self::assertSame([9, 1], $this->stored($empty));
        self::assertSame([Warehouse::MAIN_ID => 10, self::OTHER_WAREHOUSE => 4], $this->units($stocked));
        self::assertSame([self::OTHER_WAREHOUSE => 9], $this->units($empty));
    }

    public function testTheUnitsTheWarehouseAlreadyHoldsAreUnchangedAndARepeatedUnitMovesNothingAgain(): void
    {
        $variantId = $this->variant('IMP-U', 10);
        $same = self::unit(2, ['sku' => 'IMP-U', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '10']);

        self::assertSame(ImportOutcome::Unchanged, $this->applier->check([$same])[0]->outcome);
        self::assertSame(ImportOutcome::Unchanged, $this->applier->apply($same, self::author()));
        self::assertSame([10, 1], $this->stored($variantId));
        self::assertSame([], $this->corrections($variantId));

        $count = self::unit(3, ['sku' => 'IMP-U', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '12']);
        self::assertSame(ImportOutcome::Changed, $this->applier->apply($count, self::author()));
        // A second run of the unit (a retry, an old copy of the message) finds the units counted.
        self::assertSame(ImportOutcome::Unchanged, $this->applier->apply($count, self::author()));
        self::assertSame([12, 2], $this->stored($variantId));
        self::assertCount(1, $this->corrections($variantId));
    }

    public function testAWarehouseTheVariantHasNoRowInHoldsNothingSoCountingZeroThereChangesNothing(): void
    {
        $this->variant('IMP-N', 10);

        $check = $this->applier->check([self::unit(4, ['sku' => 'IMP-N', 'magazyn' => 'KRAKOW', 'stan_fizyczny' => '0'])])[0];

        self::assertEquals(ImportOutcome::Unchanged, $check->outcome);
    }

    public function testAVariantWithoutAStockCountedAtZeroStoresNothing(): void
    {
        $variantId = $this->variant('IMP-Z');
        $unit = self::unit(2, ['sku' => 'IMP-Z', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '0']);

        self::assertSame(ImportOutcome::Unchanged, $this->applier->check([$unit])[0]->outcome);
        self::assertSame(ImportOutcome::Unchanged, $this->applier->apply($unit, self::author()));
        self::assertNull($this->connection->fetchOne('SELECT variant_id FROM inventory_stock_item WHERE variant_id = ?', [$variantId]) ?: null);
    }

    public function testTheCheckReadsManyRowsAndAnswersInTheirOrder(): void
    {
        $this->variant('IMP-1', 5);
        $this->variant('IMP-2', 5);

        $checks = $this->applier->check([
            self::unit(2, ['sku' => 'IMP-1', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '6']),
            self::unit(3, ['sku' => 'NIE-MA', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '6']),
            self::unit(4, ['sku' => 'IMP-2', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5']),
        ]);

        self::assertSame([ImportOutcome::Changed, null, ImportOutcome::Unchanged], array_map(static fn ($check) => $check->outcome, $checks));
        self::assertSame([[], [3], []], array_map(static fn ($check) => array_map(static fn (ImportRowError $error): int => $error->row, $check->errors), $checks));
    }

    public function testTheCheckFindsTheSkuAndTheWarehouseOfTheCodeZero(): void
    {
        $this->connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, '0', 'Zero', 3, 1)", [Uuid::v7()->toRfc4122()]);
        $this->variant('0', 5);
        $this->variant('IMP-0', 5);

        $checks = $this->applier->check([
            self::unit(2, ['sku' => '0', 'magazyn' => '0', 'stan_fizyczny' => '3']),
            self::unit(3, ['sku' => 'IMP-0', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '5']),
        ]);

        self::assertSame([[], []], array_map(static fn ($check) => $check->errors, $checks));
        self::assertSame([ImportOutcome::Changed, ImportOutcome::Unchanged], array_map(static fn ($check) => $check->outcome, $checks));
    }

    public function testTheKeyOfARowIsTheSkuInTheWarehouseSoOnlyTheSamePairRepeats(): void
    {
        self::assertSame(['sku:IMP-A/GLOWNY'], self::keysOf(['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '1']));
        self::assertSame(self::keysOf(['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '1']), self::keysOf(['sku' => ' IMP-A ', 'magazyn' => 'glowny', 'stan_fizyczny' => '2']));
        self::assertNotSame(self::keysOf(['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '1']), self::keysOf(['sku' => 'IMP-A', 'magazyn' => 'KRAKOW', 'stan_fizyczny' => '1']));
        self::assertSame([], self::keysOf(['sku' => '', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '1']));
        self::assertSame([], self::keysOf(['sku' => 'IMP-A', 'magazyn' => 'zły kod!', 'stan_fizyczny' => '1']));
    }

    /**
     * @param array<string, string> $cells
     *
     * @return list<string>
     */
    private static function keysOf(array $cells): array
    {
        return array_map(static fn (ImportKey $key): string => $key->key, new StockImportApplier(self::bus(), self::bus())->keys(self::unit(2, $cells)));
    }

    private static function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    /**
     * @param array<string, string> $cells
     */
    private static function unit(int $row, array $cells): ImportUnit
    {
        return new ImportUnit([$row => $cells]);
    }

    private static function author(): ImportAuthor
    {
        return new ImportAuthor('kc-staff', 'Ewa', self::IMPORT_ID);
    }

    /**
     * A Catalog variant of the SKU, with a stock of the units in the main warehouse (none without units).
     */
    private function variant(string $sku, ?int $physical = null, int $reserved = 0): string
    {
        $category = CategoryFactory::createOne(['id' => Uuid::v7()->toRfc4122()]);
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($category);
        $product = ProductFactory::createOne([
            'mainCategory' => $category, 'variantAxes' => ['Kolor'],
            'variants' => [['id' => Uuid::v7()->toRfc4122(), 'values' => ['zielony'], 'sku' => $sku]],
        ]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());
        $variantId = $product->variants()->toList()[0]->id()->toString();
        if (null !== $physical) {
            StockFixture::stock($this->connection, $physical, $reserved, variantId: $variantId, productId: $product->id()->toString());
        }

        return $variantId;
    }

    /**
     * @return array{int, int} the physical units and the version
     */
    private function stored(string $variantId): array
    {
        $row = $this->connection->fetchAssociative('SELECT physical, version FROM inventory_stock_item WHERE variant_id = ?', [$variantId]);
        \assert(\is_array($row) && \is_int($row['physical']) && \is_int($row['version']));

        return [$row['physical'], $row['version']];
    }

    /**
     * @return array<string, int>
     */
    private function units(string $variantId): array
    {
        /** @var array<string, int> */
        return $this->connection->fetchAllKeyValue('SELECT warehouse_id, physical FROM inventory_warehouse_stock WHERE variant_id = ? ORDER BY physical DESC', [$variantId]);
    }

    /**
     * @return list<array<string, mixed>> the corrections, without the receipt of the stock fixture
     */
    private function corrections(string $variantId): array
    {
        return $this->connection->fetchAllAssociative(
            "SELECT type, physical_delta, physical_after, reason, note, source, actor_id, actor_name, warehouse_id FROM inventory_stock_movement WHERE variant_id = ? AND type = 'correction' ORDER BY id",
            [$variantId],
        );
    }
}
