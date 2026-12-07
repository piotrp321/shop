<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Csv;

/**
 * The reading of a CSV file of an import in the format of CsvFormat, from a stream (never whole in memory): the header
 * once, then the records of any part of the file from a byte offset, so a batch reads one range of the object after
 * another (docs/features/csv-transfer/spec.md, F6).
 *
 * The header names the columns: matched by name after trimming and in lower case, in any order. Every required column
 * must be there, an optional one is read only when it is there, a descriptive one (a column of the export the import
 * skips) is allowed and ignored, and any other column is an error of the file (F5). A record is numbered like the row
 * of a spreadsheet: the header is row 1, a blank line is a row too (and is skipped), and a quoted cell with line breaks
 * stays in its one row.
 */
final class CsvFile
{
    private const string NOT_UTF8 = 'Zapisz plik jako „CSV UTF-8”.';
    private const int SHOWN = 60;

    private function __construct()
    {
    }

    /**
     * Reads the header at the start of the stream.
     *
     * @param resource     $handle      a readable stream at the start of the file
     * @param list<string> $required    column names in lower case
     * @param list<string> $optional    column names in lower case
     * @param list<string> $descriptive column names in lower case
     *
     * @throws InvalidCsvFile
     */
    public static function header($handle, array $required, array $optional, array $descriptive): CsvHeader
    {
        $header = self::record($handle);
        if (null === $header) {
            throw new InvalidCsvFile('Plik jest pusty.');
        }
        if (isset($header[0]) && str_starts_with($header[0], CsvFormat::BOM)) {
            $header[0] = substr($header[0], \strlen(CsvFormat::BOM));
        }
        if ([''] === $header || [null] === $header) {
            throw new InvalidCsvFile(null === self::record($handle) ? 'Plik jest pusty.' : 'Pierwszy wiersz pliku musi zawierać nazwy kolumn.');
        }
        if (!mb_check_encoding(implode('', $header), 'UTF-8')) {
            throw new InvalidCsvFile('Nagłówek nie jest tekstem UTF-8. '.self::NOT_UTF8);
        }
        foreach ($header as $position => $name) {
            // A tab around a name is trimmed like a space; any other control character (a NUL, a line ended by CR alone) is not.
            if (1 === preg_match('/[^\P{Cc}\t]|[\x{2028}\x{2029}]/u', (string) $name)) {
                throw new InvalidCsvFile(\sprintf('Nazwa kolumny %d zawiera znak sterujący.', $position + 1));
            }
        }

        $names = array_map(static fn (?string $name): string => mb_strtolower(trim((string) $name)), $header);
        $positions = [];
        $seen = [];
        foreach ($names as $position => $name) {
            if (isset($seen[$name])) {
                throw new InvalidCsvFile(\sprintf('Kolumna %s występuje w nagłówku więcej niż raz.', '' === $name ? 'bez nazwy' : self::shown($name)));
            }
            $seen[$name] = true;
            if (\in_array($name, $required, true) || \in_array($name, $optional, true)) {
                $positions[$name] = $position;
            } elseif (!\in_array($name, $descriptive, true)) {
                throw new InvalidCsvFile(self::unknown($name, $position, $header, $required));
            }
        }
        foreach ($required as $name) {
            if (!isset($positions[$name])) {
                throw new InvalidCsvFile(\sprintf('W nagłówku brakuje kolumny %s.', $name));
            }
        }
        $end = ftell($handle);
        \assert(false !== $end);

        return new CsvHeader($positions, \count($header), $end);
    }

    /**
     * The records after the header from where the stream stands, numbered on from the given row. A record that is not
     * valid (another number of cells than the header, a text that is not UTF-8) is returned with its error and without
     * cells; the stream goes on with the next one.
     *
     * @param resource $handle a readable stream at the start of a record
     * @param int      $after  the number of the row before the first record (1 right after the header)
     *
     * @return \Generator<int, CsvRecord>
     */
    public static function records($handle, CsvHeader $header, int $after): \Generator
    {
        $number = $after;
        while (true) {
            ++$number;
            $cells = self::record($handle);
            if (null === $cells) {
                return;
            }
            $end = ftell($handle);
            \assert(false !== $end);
            if ([null] === $cells || [''] === $cells) {
                continue;
            }
            if (\count($cells) !== $header->width) {
                yield new CsvRecord($number, $end, null, \sprintf('Wiersz ma %d %s, a nagłówek %d.', \count($cells), self::columnsWord(\count($cells)), $header->width));

                continue;
            }
            if (!mb_check_encoding(implode('', $cells), 'UTF-8')) {
                yield new CsvRecord($number, $end, null, 'Wiersz nie jest tekstem UTF-8. '.self::NOT_UTF8);

                continue;
            }

            $row = [];
            foreach ($header->positions as $name => $position) {
                $row[$name] = CsvFormat::unguard((string) $cells[$position]);
            }

            yield new CsvRecord($number, $end, $row, null);
        }
    }

    /**
     * @param list<string|null> $header
     * @param list<string>      $required
     */
    private static function unknown(string $name, int $position, array $header, array $required): string
    {
        if ('' === $name) {
            return \sprintf('Kolumna %d nie ma nazwy.', $position + 1);
        }
        // A file of one column whose header holds a comma was most likely saved with another separator.
        if (1 === \count($header) && str_contains((string) $header[0], ',')) {
            return \sprintf('Nieznana kolumna %s. Kolumny rozdziela średnik (;), a wymagane to: %s.', self::shown($name), implode(', ', $required));
        }

        return \sprintf('Nieznana kolumna %s.', self::shown($name));
    }

    /**
     * A name of the file in a message, at most 60 characters: the message is stored with the job and listed.
     */
    private static function shown(string $name): string
    {
        return mb_strlen($name) > self::SHOWN ? mb_substr($name, 0, self::SHOWN).'…' : $name;
    }

    /**
     * @param resource $handle
     *
     * @return list<string|null>|null null at the end of the stream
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
