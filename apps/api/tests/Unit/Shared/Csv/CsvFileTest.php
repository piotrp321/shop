<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Csv;

use App\Shared\Infrastructure\Csv\CsvFile;
use App\Shared\Infrastructure\Csv\InvalidCsvFile;
use PHPUnit\Framework\TestCase;

final class CsvFileTest extends TestCase
{
    public function testItReadsTheKnownColumnsByNameInAnyOrderSkippingBlankLinesAndNumbersRowsLikeASpreadsheet(): void
    {
        $file = self::open("\xEF\xBB\xBFProdukt;CENA_brutto; SKU \r\nNamiot;\"129,99\";ab-1\r\n\r\nKurtka;'=1;ab-2\n", ['sku', 'cena_brutto']);

        self::assertSame([
            2 => ['cena_brutto' => '129,99', 'sku' => 'ab-1'],
            4 => ['cena_brutto' => '=1', 'sku' => 'ab-2'],
        ], iterator_to_array($file->rows()));
    }

    public function testAnOptionalColumnIsReadOnlyWhenTheHeaderHasIt(): void
    {
        $with = self::open("id;opis\nx;długi\n", ['id'], ['opis', 'marka']);
        $without = self::open("id\nx\n", ['id'], ['opis', 'marka']);

        self::assertSame([2 => ['id' => 'x', 'opis' => 'długi']], iterator_to_array($with->rows()));
        self::assertSame(['id', 'opis'], $with->columns());
        self::assertSame([2 => ['id' => 'x']], iterator_to_array($without->rows()));
    }

    public function testAQuotedCellMayHoldLineBreaksAndTheNextRowKeepsItsSpreadsheetNumber(): void
    {
        $file = self::open("id;opis\na;\"one\ntwo\"\nb;x\n", ['id', 'opis']);

        self::assertSame([2 => ['id' => 'a', 'opis' => "one\ntwo"], 3 => ['id' => 'b', 'opis' => 'x']], iterator_to_array($file->rows()));
    }

    public function testAnEmptyFileIsRefused(): void
    {
        self::assertRefused('', ['sku'], 'Plik jest pusty.');
    }

    public function testAMissingRequiredColumnIsRefusedByName(): void
    {
        self::assertRefused("sku;nazwa\n", ['sku', 'cena_brutto'], 'W nagłówku brakuje kolumny cena_brutto.');
    }

    public function testATwiceNamedColumnIsRefused(): void
    {
        self::assertRefused("sku;SKU;cena_brutto\n", ['sku', 'cena_brutto'], 'Kolumna sku występuje w nagłówku więcej niż raz.');
    }

    public function testACommaSeparatedFileIsRefusedWithTheSeparatorItNeeds(): void
    {
        self::assertRefused("sku,cena_brutto\nA,1\n", ['sku', 'cena_brutto'], 'W nagłówku brakuje kolumny sku. Kolumny rozdziela średnik (;).');
    }

    public function testARowWithAnotherNumberOfCellsIsRefusedWithItsNumber(): void
    {
        $file = self::open("sku;cena_brutto\nA;1\nB;2;3\n", ['sku', 'cena_brutto']);

        self::assertRowsRefused($file, 'Wiersz 3 ma 3 kolumny, a nagłówek 2.');
    }

    public function testTextThatIsNotUtf8IsRefused(): void
    {
        $file = self::open("sku;cena_brutto\n\xA3\xB1;1\n", ['sku', 'cena_brutto']);

        self::assertRowsRefused($file, 'Wiersz 2 nie jest tekstem UTF-8. Zapisz plik jako „CSV UTF-8”.');
    }

    public function testAHeaderThatIsNotUtf8IsRefused(): void
    {
        self::assertRefused("sku;cena\xA3\n", ['sku'], 'Nagłówek nie jest tekstem UTF-8. Zapisz plik jako „CSV UTF-8”.');
    }

    public function testMoreRowsThanTheLimitAreRefused(): void
    {
        $file = CsvFile::fromStream(self::stream("sku\nA\nB\nC\n"), ['sku'], [], 2);

        self::assertRowsRefused($file, 'Plik ma więcej niż 2 wierszy danych.');
    }

    public function testFileWithOnlyAHeaderHasNoRows(): void
    {
        self::assertSame([], iterator_to_array(self::open("sku\n", ['sku'])->rows()));
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function open(string $content, array $required, array $optional = []): CsvFile
    {
        return CsvFile::fromStream(self::stream($content), $required, $optional, 1000);
    }

    /**
     * @return resource
     */
    private static function stream(string $content)
    {
        $handle = fopen('php://memory', 'w+');
        \assert(false !== $handle);
        fwrite($handle, $content);
        rewind($handle);

        return $handle;
    }

    /**
     * @param list<string> $required
     */
    private static function assertRefused(string $content, array $required, string $message): void
    {
        try {
            self::open($content, $required);
            self::fail('The file was accepted.');
        } catch (InvalidCsvFile $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    private static function assertRowsRefused(CsvFile $file, string $message): void
    {
        try {
            iterator_to_array($file->rows());
            self::fail('The rows were accepted.');
        } catch (InvalidCsvFile $e) {
            self::assertSame($message, $e->getMessage());
        }
    }
}
