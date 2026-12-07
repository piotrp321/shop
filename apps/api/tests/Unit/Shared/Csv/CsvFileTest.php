<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Csv;

use App\Shared\Infrastructure\Csv\CsvFile;
use App\Shared\Infrastructure\Csv\CsvHeader;
use App\Shared\Infrastructure\Csv\CsvRecord;
use App\Shared\Infrastructure\Csv\InvalidCsvFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvFileTest extends TestCase
{
    public function testItReadsTheKnownColumnsByNameInAnyOrderSkippingBlankLinesAndNumbersRowsLikeASpreadsheet(): void
    {
        $records = self::records("\xEF\xBB\xBFProdukt;CENA_brutto; SKU \r\nNamiot;\"129,99\";ab-1\r\n\r\nKurtka;'=1;ab-2\n", ['sku', 'cena_brutto'], descriptive: ['produkt']);

        self::assertSame([
            2 => ['cena_brutto' => '129,99', 'sku' => 'ab-1'],
            4 => ['cena_brutto' => '=1', 'sku' => 'ab-2'],
        ], self::cells($records));
    }

    public function testAnOptionalColumnIsReadOnlyWhenTheHeaderHasIt(): void
    {
        self::assertSame([2 => ['id' => 'x', 'opis' => 'długi']], self::cells(self::records("id;opis\nx;długi\n", ['id'], ['opis', 'marka'])));
        self::assertSame([2 => ['id' => 'x']], self::cells(self::records("id\nx\n", ['id'], ['opis', 'marka'])));
    }

    public function testAQuotedCellMayHoldLineBreaksAndTheNextRowKeepsItsSpreadsheetNumber(): void
    {
        $records = self::records("id;opis\na;\"one\ntwo\"\nb;x\n", ['id', 'opis']);

        self::assertSame([2 => ['id' => 'a', 'opis' => "one\ntwo"], 3 => ['id' => 'b', 'opis' => 'x']], self::cells($records));
    }

    public function testEveryRecordKnowsTheByteRightAfterItSoTheNextBatchReadsOnFromThere(): void
    {
        $content = "sku;cena_brutto\nA;1\nB;2\nC;3\n";
        $stream = self::stream($content);
        $header = CsvFile::header($stream, ['sku', 'cena_brutto'], [], []);
        $first = iterator_to_array(CsvFile::records($stream, $header, 1), false);

        self::assertSame(\strlen("sku;cena_brutto\n"), $header->end);
        self::assertSame([\strlen("sku;cena_brutto\nA;1\n"), \strlen("sku;cena_brutto\nA;1\nB;2\n"), \strlen($content)], array_map(static fn (CsvRecord $record): int => $record->end, $first));

        $rest = self::stream(substr($content, $first[0]->end));
        self::assertSame([3 => ['sku' => 'B', 'cena_brutto' => '2'], 4 => ['sku' => 'C', 'cena_brutto' => '3']], self::cells(iterator_to_array(CsvFile::records($rest, $header, 2), false)));
    }

    public function testTheStoredHeaderReadsTheSameRecords(): void
    {
        $stream = self::stream("sku;Produkt;cena_brutto\nA;Namiot;1\n");
        $header = CsvHeader::fromArray(CsvFile::header($stream, ['sku', 'cena_brutto'], [], ['produkt'])->toArray());

        self::assertSame([2 => ['sku' => 'A', 'cena_brutto' => '1']], self::cells(iterator_to_array(CsvFile::records($stream, $header, 1), false)));
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function refusedHeaders(): iterable
    {
        yield 'an empty file' => ['', ['sku'], 'Plik jest pusty.'];
        yield 'a missing required column' => ["sku;cena_netto\n", ['sku'], 'Nieznana kolumna cena_netto.'];
        yield 'a missing required column by name' => ["sku\n", ['sku', 'cena_brutto'], 'W nagłówku brakuje kolumny cena_brutto.'];
        yield 'a column named twice' => ["sku;SKU;cena_brutto\n", ['sku', 'cena_brutto'], 'Kolumna sku występuje w nagłówku więcej niż raz.'];
        yield 'a column without a name' => ["sku;;cena_brutto\n", ['sku', 'cena_brutto'], 'Kolumna 2 nie ma nazwy.'];
        yield 'another separator' => ["sku,cena_brutto\nA,1\n", ['sku', 'cena_brutto'], 'Nieznana kolumna sku,cena_brutto. Kolumny rozdziela średnik (;), a wymagane to: sku, cena_brutto.'];
        yield 'a file of only the byte order mark' => ["\xEF\xBB\xBF", ['sku'], 'Plik jest pusty.'];
        yield 'a blank first line' => ["\nsku\nA\n", ['sku'], 'Pierwszy wiersz pliku musi zawierać nazwy kolumn.'];
        yield 'a control character at the end of a name' => ["sku\0;cena_brutto\n", ['sku', 'cena_brutto'], 'Nazwa kolumny 1 zawiera znak sterujący.'];
        yield 'lines ended by CR alone' => ["sku;cena_brutto\rA;1\r", ['sku', 'cena_brutto'], 'Nazwa kolumny 2 zawiera znak sterujący.'];
        yield 'a long unknown name, shortened' => ['sku;'.str_repeat('x', 61)."\n", ['sku'], 'Nieznana kolumna '.str_repeat('x', 60).'….'];
        yield 'a header that is not UTF-8' => ["sku;cena\xA3\n", ['sku'], 'Nagłówek nie jest tekstem UTF-8. Zapisz plik jako „CSV UTF-8”.'];
    }

    /**
     * @param list<string> $required
     */
    #[DataProvider('refusedHeaders')]
    public function testAHeaderIsRefusedWithItsReason(string $content, array $required, string $message): void
    {
        try {
            CsvFile::header(self::stream($content), $required, [], []);
            self::fail('The header was accepted.');
        } catch (InvalidCsvFile $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testARecordThatIsNotValidCarriesItsReasonAndTheNextOneIsReadOn(): void
    {
        $records = self::records("sku;cena_brutto\nA;1\nB;2;3\n\xA3\xB1;1\nC\nD;4\n", ['sku', 'cena_brutto']);

        self::assertSame([
            2 => null,
            3 => 'Wiersz ma 3 kolumny, a nagłówek 2.',
            4 => 'Wiersz nie jest tekstem UTF-8. Zapisz plik jako „CSV UTF-8”.',
            5 => 'Wiersz ma 1 kolumnę, a nagłówek 2.',
            6 => null,
        ], array_combine(array_map(static fn (CsvRecord $record): int => $record->number, $records), array_map(static fn (CsvRecord $record): ?string => $record->error, $records)));
        self::assertNull($records[1]->cells);
    }

    public function testAFileWithOnlyAHeaderHasNoRecords(): void
    {
        self::assertSame([], self::records("sku\n", ['sku']));
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     * @param list<string> $descriptive
     *
     * @return list<CsvRecord>
     */
    private static function records(string $content, array $required, array $optional = [], array $descriptive = []): array
    {
        $stream = self::stream($content);
        $header = CsvFile::header($stream, $required, $optional, $descriptive);

        return iterator_to_array(CsvFile::records($stream, $header, 1), false);
    }

    /**
     * @param list<CsvRecord> $records
     *
     * @return array<int, array<string, string>|null>
     */
    private static function cells(array $records): array
    {
        $cells = [];
        foreach ($records as $record) {
            $cells[$record->number] = $record->cells;
        }

        return $cells;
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
}
