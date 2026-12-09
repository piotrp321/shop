<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\UI\Import;

use App\Catalog\UI\Http\Import\ProductImportRow;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use PHPUnit\Framework\TestCase;

/**
 * The rows of one product of the import (docs/features/csv-transfer/spec.md, I5, I9) read without the data.
 */
final class ProductImportRowTest extends TestCase
{
    public function testTheFieldsOfTheProductComeFromTheFirstRowAndEachRowIsAVariant(): void
    {
        $read = ProductImportRow::read(new ImportUnit([
            2 => self::row(['sku' => 'kosz-m', 'wartosc_1' => 'M', 'ean' => '5901234123457']),
            3 => self::row(['sku' => 'KOSZ-L', 'wartosc_1' => 'L', 'ean' => '']),
        ]));

        self::assertSame([], $read->errors);
        self::assertSame(2, $read->firstRow);
        self::assertSame('KOSZ-1', $read->code);
        self::assertSame(['slug' => '', 'nazwa' => 'Koszulka', 'marka' => 'Hallen', 'krotki_opis' => '', 'opis' => '', 'klasa_podatkowa' => 'standard'], $read->fields);
        self::assertSame('published', $read->status);
        self::assertSame('odziez/koszulki', $read->mainCategory);
        self::assertSame(['promocje', 'odziez'], $read->additionalCategories);
        self::assertSame([['name' => 'Materiał', 'value' => 'Bawełna', 'number' => 1], ['name' => 'Kraj', 'value' => 'Polska', 'number' => 3]], $read->parameters, 'an empty pair is skipped');
        self::assertSame([['name' => 'Rozmiar', 'number' => 1]], $read->axes);
        self::assertSame([
            ['row' => 2, 'sku' => 'KOSZ-M', 'values' => ['M'], 'ean' => '5901234123457'],
            ['row' => 3, 'sku' => 'KOSZ-L', 'values' => ['L'], 'ean' => ''],
        ], $read->variants);
    }

    public function testAColumnTheFileLacksIsNullSoTheFieldStays(): void
    {
        $read = ProductImportRow::read(new ImportUnit([2 => ['kod_produktu' => 'KOSZ-1', 'sku' => 'KOSZ-M', 'nazwa' => 'Nowa nazwa']]));

        self::assertSame([], $read->errors);
        self::assertSame(['nazwa' => 'Nowa nazwa'], $read->fields);
        self::assertNull($read->status);
        self::assertNull($read->mainCategory);
        self::assertNull($read->additionalCategories);
        self::assertNull($read->parameters);
        self::assertNull($read->axes);
        self::assertSame([['row' => 2, 'sku' => 'KOSZ-M', 'values' => null, 'ean' => null]], $read->variants);
    }

    public function testAFieldOfTheProductDifferentInALaterRowIsAnErrorOfThatRow(): void
    {
        $read = ProductImportRow::read(new ImportUnit([
            2 => self::row(['sku' => 'KOSZ-M', 'wartosc_1' => 'M']),
            3 => self::row(['sku' => 'KOSZ-L', 'wartosc_1' => 'L', 'nazwa' => 'Inna']),
        ]));

        self::assertEquals([new ImportRowError(3, 'nazwa', 'Pole produktu różni się od wiersza 2 tego produktu. Wiersze jednego produktu mają te same pola produktu.')], $read->errors);
    }

    /**
     * @param array<string, string> $cells
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCells')]
    public function testAnInvalidCellIsAnErrorAtItsColumn(array $cells, string $column, string $reason): void
    {
        $read = ProductImportRow::read(new ImportUnit([2 => self::row($cells)]));

        self::assertEquals([new ImportRowError(2, $column, $reason)], $read->errors);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function invalidCells(): iterable
    {
        yield 'no code' => [['kod_produktu' => ' '], 'kod_produktu', 'Kod produktu jest wymagany.'];
        yield 'invalid code' => [['kod_produktu' => 'Kod z ą'], 'kod_produktu', 'Kod produktu może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.'];
        yield 'invalid SKU' => [['sku' => '-SKU'], 'sku', 'SKU może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.'];
        yield 'no status' => [['status' => ''], 'status', 'Status jest wymagany.'];
        yield 'unknown status' => [['status' => 'aktywny'], 'status', 'Status musi mieć wartość szkic albo opublikowany.'];
        yield 'no main category' => [['kategoria_glowna' => ' / '], 'kategoria_glowna', 'Kategoria główna jest wymagana.'];
        yield 'a value without its axis' => [['wartosc_2' => 'Czarny'], 'wartosc_2', 'Wartość wariantu wymaga nazwy osi w kolumnie os_2.'];
    }

    public function testARowWithoutSkuIsNoVariantOfTheFileButItsRowIsKnown(): void
    {
        $read = ProductImportRow::read(new ImportUnit([2 => self::row(['sku' => 'KOSZ-M']), 3 => self::row(['sku' => ' ', 'wartosc_1' => 'L'])]));

        self::assertSame([], $read->errors);
        self::assertSame(['KOSZ-M'], array_column($read->variants, 'sku'));
        self::assertSame([3], $read->rowsWithoutSku);
    }

    public function testTheStatusIsReadWithoutRegardToCaseAndSpaces(): void
    {
        self::assertSame('draft', ProductImportRow::read(new ImportUnit([2 => self::row(['status' => ' Szkic '])]))->status);
    }

    public function testThePairsAreTheParametersAndTheAxesWithTheirValues(): void
    {
        $pairs = ProductImportRow::pairs();

        self::assertCount(32, $pairs);
        self::assertSame(['parametr_1_nazwa', 'parametr_1_wartosc'], $pairs[0]);
        self::assertSame(['os_2', 'wartosc_2'], $pairs[31]);
    }

    /**
     * A row of every column of the format, with the given cells.
     *
     * @param array<string, string> $cells
     *
     * @return array<string, string>
     */
    private static function row(array $cells): array
    {
        $row = array_fill_keys(['kod_produktu', ...ProductImportRow::optionalColumns(), 'sku'], '');

        return [
            ...$row,
            'kod_produktu' => 'kosz-1', 'nazwa' => 'Koszulka', 'marka' => 'Hallen', 'status' => 'opublikowany', 'klasa_podatkowa' => 'standard',
            'kategoria_glowna' => '/odziez/koszulki/', 'kategorie_dodatkowe' => 'promocje| |odziez',
            'parametr_1_nazwa' => 'Materiał', 'parametr_1_wartosc' => 'Bawełna', 'parametr_3_nazwa' => 'Kraj', 'parametr_3_wartosc' => 'Polska',
            'os_1' => 'Rozmiar', 'wartosc_1' => 'M', 'sku' => 'KOSZ-M',
            ...$cells,
        ];
    }
}
