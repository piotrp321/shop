<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Import;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\SetVariantPrice;
use App\Pricing\Application\Query\GetImportPrices;
use App\Pricing\Application\Query\ImportPrice;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\GrossPriceOutOfRange;
use App\Pricing\Domain\Price\PriceModifiedConcurrently;
use App\Pricing\Domain\Price\VariantNotFound;
use App\Pricing\Domain\Promotion\PriceLockedByPromotion;
use App\Pricing\Domain\Tax\TaxClassWithoutRate;
use App\Shared\Domain\CodeText;
use App\Shared\Infrastructure\Csv\CsvFormat;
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
 * The CSV import of prices (docs/features/csv-transfer/spec.md, I7, I9, I10): a row is a unit, `sku` names the variant
 * and `cena_brutto` its new gross in złoty. The change is SetVariantPrice by the author of the job, based on the
 * version read just before it, so it goes to the history of the price; the same gross at the current rate sends no
 * command. The descriptive columns of the export of prices are skipped, so its header is accepted; a row without a SKU
 * or a gross is an error (I9).
 */
final readonly class PriceImportApplier implements ImportApplier
{
    private const string SKU = 'sku';
    private const string GROSS = 'cena_brutto';
    private const string SKU_REQUIRED = 'SKU jest wymagane.';
    private const string SKU_INVALID = 'SKU może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.';
    private const string SKU_UNKNOWN = 'Nie ma wariantu o tym SKU.';
    private const string GROSS_REQUIRED = 'Cena brutto jest wymagana.';
    private const string GROSS_INVALID = 'Cena brutto musi być kwotą w złotych, np. 129,99.';
    private const string GROSS_RANGE = 'Cena brutto musi wynosić od 0,01 zł do 999 999,99 zł.';
    private const string NO_RATE = 'Klasa podatkowa produktu nie ma stawki VAT.';

    public function __construct(
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
    ) {
    }

    public function type(): string
    {
        return 'prices';
    }

    public function attribute(): string
    {
        return PermissionCatalog::PRICING_PRICES_IMPORT;
    }

    public function fileName(): string
    {
        return 'ceny';
    }

    public function required(): array
    {
        return [self::SKU, self::GROSS];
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
        return [[self::SKU, self::GROSS], ['KOSZULKA-CZARNA-M', '129,99']];
    }

    public function unitKey(array $cells): ?string
    {
        return null;
    }

    public function keys(ImportUnit $unit): array
    {
        $row = $unit->firstRow();
        try {
            $sku = CodeText::optional($unit->rows[$row][self::SKU] ?? '', 'Sku');
        } catch (\InvalidArgumentException) {
            return [];
        }

        return null === $sku ? [] : [new ImportKey('sku:'.$sku, $row, self::SKU, $sku)];
    }

    public function check(array $units): array
    {
        $rows = array_map(self::read(...), $units);
        $prices = $this->prices(array_values(array_filter(array_map(static fn (array $row): ?string => $row['sku'], $rows), static fn (?string $sku): bool => null !== $sku)));

        return array_map(static function (array $row) use ($prices): ImportCheck {
            $errors = self::errors($row, $prices);
            if ([] !== $errors) {
                return ImportCheck::invalid($errors);
            }
            \assert(null !== $row['sku'] && null !== $row['gross']);

            return ImportCheck::valid($prices[$row['sku']]->unchangedBy($row['gross']) ? ImportOutcome::Unchanged : ImportOutcome::Changed);
        }, $rows);
    }

    public function apply(ImportUnit $unit, ImportAuthor $author): ImportOutcome
    {
        $row = self::read($unit);
        $prices = null === $row['sku'] ? [] : $this->prices([$row['sku']]);
        $errors = self::errors($row, $prices);
        if ([] !== $errors) {
            throw new ImportUnitRejected($errors);
        }
        \assert(null !== $row['sku'] && null !== $row['gross']);
        $price = $prices[$row['sku']];
        if ($price->unchangedBy($row['gross'])) {
            return ImportOutcome::Unchanged;
        }

        try {
            $this->commandBus->dispatch(SetVariantPrice::byStaff($price->variantId, $row['gross'], $price->version, $author->staffId, $author->staffName, audited: false));
        } catch (PriceModifiedConcurrently $concurrent) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::GROSS, $concurrent->getMessage())], true, $concurrent);
        } catch (PriceLockedByPromotion $locked) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::GROSS, $locked->getMessage())], previous: $locked);
        } catch (GrossPriceOutOfRange $range) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::GROSS, self::GROSS_RANGE)], previous: $range);
        } catch (VariantNotFound $missing) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], self::SKU, self::SKU_UNKNOWN)], previous: $missing);
        } catch (TaxClassWithoutRate $noRate) {
            throw new ImportUnitRejected([new ImportRowError($row['row'], '', self::NO_RATE)], previous: $noRate);
        }

        return ImportOutcome::Changed;
    }

    /**
     * The cells of the row of a unit as the import needs them, with the errors that need no read.
     *
     * @return array{row: int, sku: string|null, gross: int|null, errors: list<ImportRowError>}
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
        $gross = null;
        $text = trim($cells[self::GROSS] ?? '');
        if ('' === $text) {
            $errors[] = new ImportRowError($number, self::GROSS, self::GROSS_REQUIRED);
        } else {
            $gross = CsvFormat::parseAmount($text);
            if (null === $gross) {
                $errors[] = new ImportRowError($number, self::GROSS, self::GROSS_INVALID);
            } elseif ($gross < GrossPrice::MIN || $gross > GrossPrice::MAX) {
                $errors[] = new ImportRowError($number, self::GROSS, self::GROSS_RANGE);
                $gross = null;
            }
        }

        return ['row' => $number, 'sku' => $sku, 'gross' => $gross, 'errors' => $errors];
    }

    /**
     * @param array{row: int, sku: string|null, gross: int|null, errors: list<ImportRowError>} $row
     * @param array<string, ImportPrice>                                                       $prices
     *
     * @return list<ImportRowError>
     */
    private static function errors(array $row, array $prices): array
    {
        $errors = $row['errors'];
        if (null === $row['sku']) {
            return $errors;
        }
        $price = $prices[$row['sku']] ?? null;
        if (null === $price) {
            $errors[] = new ImportRowError($row['row'], self::SKU, self::SKU_UNKNOWN);
        } elseif ($price->inPromotion && null !== $row['gross'] && !$price->unchangedBy($row['gross'])) {
            $errors[] = new ImportRowError($row['row'], self::GROSS, new PriceLockedByPromotion()->getMessage());
        }

        return $errors;
    }

    /**
     * @param list<string> $skus
     *
     * @return array<string, ImportPrice> by SKU
     */
    private function prices(array $skus): array
    {
        if ([] === $skus) {
            return [];
        }
        $prices = $this->queryBus->dispatch(new GetImportPrices($skus))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($prices));

        /** @var array<string, ImportPrice> $prices */
        return $prices;
    }
}
