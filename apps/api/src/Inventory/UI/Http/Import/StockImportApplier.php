<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http\Import;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Command\CorrectStock;
use App\Inventory\Application\Query\GetImportStock;
use App\Inventory\Application\Query\ImportStock;
use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\InvalidStockQuantity;
use App\Inventory\Domain\Stock\PhysicalStockLimitExceeded;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockModifiedConcurrently;
use App\Inventory\Domain\Stock\VariantNotFound;
use App\Inventory\Domain\Warehouse\InvalidWarehouse;
use App\Inventory\Domain\Warehouse\UnknownWarehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Shared\Domain\CodeText;
use App\Shared\Infrastructure\Import\ImportApplier;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportCheck;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The CSV import of stock (docs/features/csv-transfer/spec.md, I8, I9, I10): a row is a unit, `sku` names the variant,
 * `magazyn` the code of the warehouse and `stan_fizyczny` the units counted on its shelf. The change is CorrectStock by
 * the author of the job (reason inventory_count, the job in the note), based on the version of the stock read just
 * before it, so it goes to the history of the stock; the units the warehouse already holds send no command. The
 * descriptive columns of the export of stock are skipped, so its header is accepted; a row without a SKU, a warehouse or
 * units is an error (I9). Whether a count is allowed is decided by the stock itself (ImportStockVariant).
 */
final readonly class StockImportApplier implements ImportApplier
{
    private const string SKU = 'sku';
    private const string WAREHOUSE = 'magazyn';
    private const string PHYSICAL = 'stan_fizyczny';
    private const string SKU_REQUIRED = 'SKU jest wymagane.';
    private const string SKU_INVALID = 'SKU może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.';
    private const string SKU_UNKNOWN = 'Nie ma wariantu o tym SKU.';
    private const string WAREHOUSE_REQUIRED = 'Kod magazynu jest wymagany.';
    private const string WAREHOUSE_UNKNOWN = 'Nie ma magazynu o tym kodzie.';
    private const string PHYSICAL_REQUIRED = 'Stan fizyczny jest wymagany.';
    private const string PHYSICAL_INVALID = 'Stan fizyczny musi być liczbą całkowitą od 0 do 1 000 000.';

    public function __construct(
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
    ) {
    }

    public function type(): string
    {
        return 'stock';
    }

    public function attribute(): string
    {
        return PermissionCatalog::INVENTORY_STOCK_IMPORT;
    }

    public function fileName(): string
    {
        return 'stany';
    }

    public function required(): array
    {
        return [self::SKU, self::WAREHOUSE, self::PHYSICAL];
    }

    public function optional(): array
    {
        return [];
    }

    public function descriptive(): array
    {
        return ['produkt', 'wariant', 'id_wariantu'];
    }

    public function pairs(): array
    {
        return [];
    }

    public function template(): array
    {
        return [[self::SKU, self::WAREHOUSE, self::PHYSICAL], ['KOSZULKA-CZARNA-M', 'GLOWNY', '25']];
    }

    public function unitKey(array $cells): ?string
    {
        return null;
    }

    public function keys(ImportUnit $unit): array
    {
        $row = $unit->firstRow();
        $cells = $unit->rows[$row];
        try {
            $sku = CodeText::optional($cells[self::SKU] ?? '', 'Sku');
            $code = self::code($cells[self::WAREHOUSE] ?? '');
        } catch (\InvalidArgumentException|InvalidWarehouse) {
            return [];
        }
        if (null === $sku || null === $code) {
            return [];
        }

        return [new ImportKey('sku:'.$sku.'/'.$code, $row, self::SKU, \sprintf('%s w magazynie %s', $sku, $code))];
    }

    public function check(array $units): array
    {
        $rows = array_map(self::read(...), $units);
        $stock = $this->stock(
            array_values(array_filter(array_map(static fn (array $row): ?string => $row['sku'], $rows), static fn (?string $sku): bool => null !== $sku)),
            array_values(array_filter(array_map(static fn (array $row): ?string => $row['code'], $rows), static fn (?string $code): bool => null !== $code)),
        );

        return array_map(static function (array $row) use ($stock): ImportCheck {
            [$errors, $changed] = self::judge($row, $stock);
            if ([] !== $errors) {
                return ImportCheck::invalid($errors);
            }

            return ImportCheck::valid($changed ? ImportOutcome::Changed : ImportOutcome::Unchanged);
        }, $rows);
    }

    public function apply(ImportUnit $unit, ImportAuthor $author): ImportOutcome
    {
        $row = self::read($unit);
        $stock = $this->stock(null === $row['sku'] ? [] : [$row['sku']], null === $row['code'] ? [] : [$row['code']]);
        [$errors, $changed] = self::judge($row, $stock);
        if ([] !== $errors) {
            throw new ImportUnitRejected($errors);
        }
        if (!$changed) {
            return ImportOutcome::Unchanged;
        }
        \assert(null !== $row['sku'] && null !== $row['code'] && null !== $row['physical']);
        $variant = $stock->variants[$row['sku']];

        try {
            $this->commandBus->dispatch(CorrectStock::byStaff(
                $variant->variantId,
                $stock->warehouses[$row['code']],
                $row['physical'],
                $variant->version,
                'inventory_count',
                'Import CSV '.$author->importId,
                $author->staffId,
                $author->staffName,
                audited: false,
            ));
        } catch (StockModifiedConcurrently $concurrent) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::PHYSICAL, 'Stan został zmieniony w międzyczasie.')], true, $concurrent);
        } catch (CorrectionBelowReserved|PhysicalStockLimitExceeded $refused) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::PHYSICAL, $refused->getMessage())], previous: $refused);
        } catch (InvalidStockQuantity $quantity) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::PHYSICAL, self::PHYSICAL_INVALID)], previous: $quantity);
        } catch (VariantNotFound $missing) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::SKU, self::SKU_UNKNOWN)], previous: $missing);
        } catch (UnknownWarehouse $unknown) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::WAREHOUSE, self::WAREHOUSE_UNKNOWN)], previous: $unknown);
        }

        return ImportOutcome::Changed;
    }

    /**
     * The cells of the row of a unit as the import needs them, with the errors that need no read.
     *
     * @return array{row: int, sku: string|null, code: string|null, physical: int|null, errors: list<ImportRowError>}
     */
    private static function read(ImportUnit $unit): array
    {
        $number = $unit->firstRow();
        $cells = $unit->rows[$number];
        $errors = [];
        $sku = null;
        try {
            $sku = CodeText::optional($cells[self::SKU] ?? '', 'Sku');
            if (null === $sku) {
                $errors[] = new ImportRowError($number, self::SKU, self::SKU_REQUIRED);
            }
        } catch (\InvalidArgumentException) {
            $errors[] = new ImportRowError($number, self::SKU, self::SKU_INVALID);
        }
        $code = null;
        try {
            $code = self::code($cells[self::WAREHOUSE] ?? '');
            if (null === $code) {
                $errors[] = new ImportRowError($number, self::WAREHOUSE, self::WAREHOUSE_REQUIRED);
            }
        } catch (InvalidWarehouse) {
            $errors[] = new ImportRowError($number, self::WAREHOUSE, self::WAREHOUSE_UNKNOWN);
        }
        $physical = null;
        $text = trim($cells[self::PHYSICAL] ?? '');
        if ('' === $text) {
            $errors[] = new ImportRowError($number, self::PHYSICAL, self::PHYSICAL_REQUIRED);
        } elseif (1 !== preg_match('/^\d{1,7}$/D', $text) || (int) $text > StockItem::MAX_PHYSICAL) {
            $errors[] = new ImportRowError($number, self::PHYSICAL, self::PHYSICAL_INVALID);
        } else {
            $physical = (int) $text;
        }

        return ['row' => $number, 'sku' => $sku, 'code' => $code, 'physical' => $physical, 'errors' => $errors];
    }

    /**
     * The errors of a row against the data and whether counting its units changes the stock.
     *
     * @param array{row: int, sku: string|null, code: string|null, physical: int|null, errors: list<ImportRowError>} $row
     *
     * @return array{list<ImportRowError>, bool}
     */
    private static function judge(array $row, ImportStock $stock): array
    {
        $errors = $row['errors'];
        $variant = null === $row['sku'] ? null : ($stock->variants[$row['sku']] ?? null);
        if (null !== $row['sku'] && null === $variant) {
            $errors[] = new ImportRowError($row['row'], self::SKU, self::SKU_UNKNOWN);
        }
        $warehouse = null === $row['code'] ? null : ($stock->warehouses[$row['code']] ?? null);
        if (null !== $row['code'] && null === $warehouse) {
            $errors[] = new ImportRowError($row['row'], self::WAREHOUSE, self::WAREHOUSE_UNKNOWN);
        }
        if (null === $variant || null === $warehouse || null === $row['physical']) {
            return [$errors, false];
        }

        try {
            return [$errors, $variant->changedBy($warehouse, $row['physical'])];
        } catch (CorrectionBelowReserved|PhysicalStockLimitExceeded $refused) {
            $errors[] = new ImportRowError($row['row'], self::PHYSICAL, $refused->getMessage());

            return [$errors, false];
        }
    }

    /**
     * @throws InvalidWarehouse
     */
    private static function code(string $cell): ?string
    {
        $text = trim($cell);

        return '' === $text ? null : WarehouseCode::fromString($text)->toString();
    }

    /**
     * @param list<string> $skus
     * @param list<string> $warehouseCodes
     */
    private function stock(array $skus, array $warehouseCodes): ImportStock
    {
        $stock = $this->queryBus->dispatch(new GetImportStock($skus, $warehouseCodes))->last(HandledStamp::class)?->getResult();
        \assert($stock instanceof ImportStock);

        return $stock;
    }
}
