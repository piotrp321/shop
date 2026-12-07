<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Csv;

/**
 * The one CSV format of the panel's files (export and import): UTF-8 with the byte order mark, cells separated by `;`
 * (what a Polish spreadsheet opens without an import dialog), quoted with `"` (a quote doubled), no escape character,
 * rows ended by CRLF (RFC 4180).
 *
 * A text cell that a spreadsheet would take for a formula (it starts with `=`, `+`, `-`, `@`, a tab or a carriage
 * return, also in their full-width forms) is written with an apostrophe before it (OWASP "CSV Injection"), and the
 * reader of an import takes that apostrophe off again, so an exported file comes back unchanged. A text that already
 * has apostrophes before such a start gets one more, so the reader takes off only the one of the guard. Integers are written as
 * they are: a number is never a formula.
 */
final class CsvFormat
{
    public const string BOM = "\xEF\xBB\xBF";
    public const string SEPARATOR = ';';
    public const string ENCLOSURE = '"';
    /** No escape character: a quote inside a cell is doubled, as RFC 4180 and spreadsheets expect. */
    public const string ESCAPE = '';

    private const string APOSTROPHE = "'";
    /** A formula start, after any apostrophes: the texts the guard puts an apostrophe before. */
    private const string GUARDED = "/^'*[=+\\-@\t\r＝＋－＠]/u";

    /**
     * @param resource              $handle
     * @param list<string|int|null> $cells  null is an empty cell
     */
    public static function writeRow($handle, array $cells): void
    {
        $written = fputcsv($handle, array_map(self::guard(...), $cells), self::SEPARATOR, self::ENCLOSURE, self::ESCAPE, "\r\n");
        if (false === $written) {
            throw new \RuntimeException('A row of the CSV could not be written.');
        }
    }

    /**
     * An amount in minor units (grosze) as a decimal with a comma and two decimals, without a thousands separator, as
     * a Polish spreadsheet reads a number: 12999 is "129,99", -5 is "-0,05".
     */
    public static function amount(int $minorUnits): string
    {
        $absolute = abs($minorUnits);

        return \sprintf('%s%d,%02d', $minorUnits < 0 ? '-' : '', intdiv($absolute, 100), $absolute % 100);
    }

    /**
     * An amount as amount() writes it, in minor units: digits, then a comma (or a dot) and one or two decimals, without
     * a sign or a thousands separator, spaces on the ends allowed: "129,99" is 12999, "5" is 500, "0,5" is 50.
     *
     * @return int|null null for a text that is no such amount
     */
    public static function parseAmount(string $text): ?int
    {
        if (1 !== preg_match('/^\s*(\d{1,9})(?:[,.](\d{1,2}))?\s*$/D', $text, $match)) {
            return null;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    /**
     * A moment in Polish time (Europe/Warsaw), to the second: "2026-12-02 00:15:00".
     */
    public static function polishTime(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d H:i:s');
    }

    /**
     * The text as the export wrote it before its guard: an apostrophe before a formula start is taken off.
     */
    public static function unguard(string $cell): string
    {
        if (str_starts_with($cell, self::APOSTROPHE) && 1 === preg_match(self::GUARDED, substr($cell, 1))) {
            return substr($cell, 1);
        }

        return $cell;
    }

    private static function guard(string|int|null $cell): string|int
    {
        if (null === $cell) {
            return '';
        }
        if (\is_string($cell) && 1 === preg_match(self::GUARDED, $cell)) {
            return self::APOSTROPHE.$cell;
        }

        return $cell;
    }
}
