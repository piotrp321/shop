<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Csv;

use App\Shared\Infrastructure\Csv\CsvFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function formulaStarts(): iterable
    {
        yield 'equals' => ['=SUM(A1:A2)'];
        yield 'plus' => ['+48 600'];
        yield 'minus' => ['-2+3'];
        yield 'at' => ['@cmd'];
        yield 'tab' => ["\t=1"];
        yield 'carriage return' => ["\r=1"];
        yield 'full-width equals' => ['＝1+1'];
        yield 'full-width plus' => ['＋1'];
        yield 'full-width minus' => ['－1'];
        yield 'full-width at' => ['＠x'];
        // The text already has the apostrophe of a guard: it gets one more, or the reader would take its own off.
        yield 'apostrophe before a formula start' => ["'=PROMO"];
        yield 'apostrophes before a formula start' => ["''-1"];
    }

    #[DataProvider('formulaStarts')]
    public function testATextThatASpreadsheetWouldTakeForAFormulaGetsAnApostropheAndComesBackFromIt(string $text): void
    {
        $written = self::write([$text]);

        self::assertSame(\chr(39), mb_substr(self::cells($written)[0], 0, 1));
        self::assertSame($text, CsvFormat::unguard(self::cells($written)[0]));
    }

    public function testAnIntegerIsWrittenAsItIsEvenWhenNegative(): void
    {
        self::assertSame("-5;7\r\n", self::write([-5, 7]));
    }

    public function testATextThatOnlyStartsWithAnApostropheStaysAsItIs(): void
    {
        self::assertSame("'abc", CsvFormat::unguard("'abc"));
        self::assertSame("'abc\r\n", self::write(["'abc"]));
    }

    public function testTheSeparatorQuotesAndLineBreaksAreQuotedAndNullIsAnEmptyCell(): void
    {
        self::assertSame("\"a;b\";\"say \"\"hi\"\"\";\"one\ntwo\";;x\\y\r\n", self::write(['a;b', 'say "hi"', "one\ntwo", null, 'x\\y']));
    }

    /**
     * @param list<string|int|null> $cells
     */
    private static function write(array $cells): string
    {
        $handle = fopen('php://memory', 'w+');
        \assert(false !== $handle);
        CsvFormat::writeRow($handle, $cells);
        rewind($handle);
        $written = stream_get_contents($handle);
        \assert(\is_string($written));

        return $written;
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        $cells = str_getcsv(rtrim($line, "\r\n"), ';', '"', '');

        return array_map(static fn (?string $cell): string => (string) $cell, $cells);
    }
}
