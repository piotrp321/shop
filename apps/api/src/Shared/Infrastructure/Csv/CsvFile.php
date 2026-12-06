<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Csv;

/**
 * A CSV file of an import in the format of CsvFormat, read row by row from a stream (never whole in memory).
 *
 * The header names the columns: matched by name after trimming and in lower case, in any order. Every required
 * column must be there, an optional one is read only when it is there, any other column is ignored (an exported file
 * with its descriptive columns can be imported as it is). Blank lines are skipped. A row is numbered like the row of a
 * spreadsheet: the header is row 1, a blank line is a row too, and a quoted cell with line breaks stays in its one row.
 */
final class CsvFile
{
    private const string NOT_UTF8 = 'Zapisz plik jako „CSV UTF-8”.';

    /**
     * @param resource           $handle
     * @param array<string, int> $positions the read columns by name, with their position in a row
     * @param int                $width     the number of cells of the header
     */
    private function __construct(
        private $handle,
        private readonly array $positions,
        private readonly int $width,
        private readonly int $maxRows,
    ) {
    }

    /**
     * Reads the header of the file.
     *
     * @param resource     $handle   a readable stream at the start of the file
     * @param list<string> $required column names in lower case
     * @param list<string> $optional column names in lower case
     * @param int          $maxRows  the most rows of data the file may have
     *
     * @throws InvalidCsvFile
     */
    public static function fromStream($handle, array $required, array $optional, int $maxRows): self
    {
        $header = self::record($handle);
        if (null === $header) {
            throw new InvalidCsvFile('Plik jest pusty.');
        }
        if (isset($header[0]) && str_starts_with($header[0], CsvFormat::BOM)) {
            $header[0] = substr($header[0], \strlen(CsvFormat::BOM));
        }
        if (!mb_check_encoding(implode('', $header), 'UTF-8')) {
            throw new InvalidCsvFile('Nagłówek nie jest tekstem UTF-8. '.self::NOT_UTF8);
        }

        $names = array_map(static fn (?string $name): string => mb_strtolower(trim((string) $name)), $header);
        $positions = [];
        foreach ($names as $position => $name) {
            if (!\in_array($name, $required, true) && !\in_array($name, $optional, true)) {
                continue;
            }
            if (isset($positions[$name])) {
                throw new InvalidCsvFile(\sprintf('Kolumna %s występuje w nagłówku więcej niż raz.', $name));
            }
            $positions[$name] = $position;
        }
        foreach ($required as $name) {
            if (!isset($positions[$name])) {
                // A file of one column whose header holds a comma was most likely saved with another separator.
                $hint = 1 === \count($header) && str_contains((string) $header[0], ',') ? ' Kolumny rozdziela średnik (;).' : '';

                throw new InvalidCsvFile(\sprintf('W nagłówku brakuje kolumny %s.%s', $name, $hint));
            }
        }

        // The read columns in the order of the header.
        asort($positions);

        return new self($handle, $positions, \count($header), $maxRows);
    }

    /**
     * The read columns, in the order of the header.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return array_keys($this->positions);
    }

    /**
     * The rows of data by their spreadsheet number, each with the read columns (the export's formula guard taken off).
     *
     * @return \Generator<int, array<string, string>>
     *
     * @throws InvalidCsvFile at the first row that is not valid, or past the limit of rows
     */
    public function rows(): \Generator
    {
        $count = 0;
        $number = 1;
        while (true) {
            ++$number;
            $cells = self::record($this->handle);
            if (null === $cells) {
                return;
            }
            if ([null] === $cells || [''] === $cells) {
                continue;
            }
            if (\count($cells) !== $this->width) {
                throw new InvalidCsvFile(\sprintf('Wiersz %d ma %d %s, a nagłówek %d.', $number, \count($cells), self::columnsWord(\count($cells)), $this->width));
            }
            if (!mb_check_encoding(implode('', $cells), 'UTF-8')) {
                throw new InvalidCsvFile(\sprintf('Wiersz %d nie jest tekstem UTF-8. %s', $number, self::NOT_UTF8));
            }
            if (++$count > $this->maxRows) {
                throw new InvalidCsvFile(\sprintf('Plik ma więcej niż %d wierszy danych.', $this->maxRows));
            }

            $row = [];
            foreach ($this->positions as $name => $position) {
                $row[$name] = CsvFormat::unguard((string) $cells[$position]);
            }

            yield $number => $row;
        }
    }

    /**
     * @param resource $handle
     *
     * @return list<string|null>|null null at the end of the file
     */
    private static function record($handle): ?array
    {
        $cells = fgetcsv($handle, null, CsvFormat::SEPARATOR, CsvFormat::ENCLOSURE, CsvFormat::ESCAPE);

        return false === $cells ? null : $cells;
    }

    private static function columnsWord(int $count): string
    {
        return match (true) {
            1 === $count => 'kolumnę',
            $count % 10 >= 2 && $count % 10 <= 4 && ($count % 100 < 12 || $count % 100 > 14) => 'kolumny',
            default => 'kolumn',
        };
    }
}
