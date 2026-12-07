<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Shared\Infrastructure\Csv\CsvFile;
use App\Shared\Infrastructure\Csv\CsvHeader;
use App\Shared\Infrastructure\Csv\CsvRecord;
use App\Shared\Infrastructure\Import\ImportApplier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the next whole units of a source (F6): one range of the object from the position of the job, the records in
 * it that end before the end of the range (the last one may be cut, unless the range reaches the end of the source),
 * grouped into units by the applier's key. A unit is whole when a record of another unit follows it or the source
 * ends, so a product never spans two batches.
 */
final readonly class ImportReader
{
    public function __construct(
        private GarageImportFiles $files,
        #[Autowire(param: 'app.imports.chunk_bytes')] private int $chunkBytes,
    ) {
    }

    /**
     * @param array<array-key, mixed> $header as the job stores it
     *
     * @return ImportRange|null null when the position is at the end of the source
     *
     * @throws ImportUnitTooLong when not one whole unit fits in a range
     */
    public function read(string $id, ImportApplier $applier, array $header, int $size, int $byteOffset, int $rowNumber, int $limit): ?ImportRange
    {
        $length = min($this->chunkBytes, $size - $byteOffset);
        if ($length <= 0) {
            return null;
        }
        $ended = $byteOffset + $length >= $size;
        $range = $this->files->read($id, $byteOffset, $length);
        try {
            return $this->units($applier, CsvHeader::fromArray($header), $range, $length, $ended, $byteOffset, $rowNumber, $limit, $size);
        } finally {
            fclose($range);
        }
    }

    /**
     * @param resource $range
     */
    private function units(ImportApplier $applier, CsvHeader $header, $range, int $length, bool $ended, int $byteOffset, int $rowNumber, int $limit, int $size): ImportRange
    {
        /** @var list<non-empty-list<CsvRecord>> $units */
        $units = [];
        $keys = [];
        $whole = true;
        foreach (CsvFile::records($range, $header, $rowNumber) as $record) {
            if (!$ended && $record->end >= $length) {
                // Cut by the end of the range: the next batch reads it again from its start.
                $whole = false;
                break;
            }
            $key = null === $record->cells ? null : $applier->unitKey($record->cells);
            $last = \count($units) - 1;
            if (null !== $key && $last >= 0 && $keys[$last] === $key) {
                $units[$last][] = $record;
                continue;
            }
            if ([] !== $units && \count($units) === $limit) {
                // The record of the next unit closes the last one.
                return self::range($units, $byteOffset, false);
            }
            $units[] = [$record];
            $keys[] = $key;
        }

        if ($ended && $whole) {
            // Every record was read, and blank lines after the last one end the source too.
            return new ImportRange($units, $size, [] === $units ? $rowNumber : $units[\count($units) - 1][\count($units[\count($units) - 1]) - 1]->number, true);
        }
        // The last unit may go on in the next range, unless its key makes it one record.
        if ([] !== $units && null !== $keys[\count($units) - 1]) {
            array_pop($units);
        }
        if ([] === $units) {
            throw new ImportUnitTooLong($rowNumber + 1, $this->chunkBytes);
        }

        return self::range($units, $byteOffset, false);
    }

    /**
     * @param non-empty-list<non-empty-list<CsvRecord>> $units
     */
    private static function range(array $units, int $byteOffset, bool $ended): ImportRange
    {
        $unit = $units[\count($units) - 1];
        $last = $unit[\count($unit) - 1];

        return new ImportRange($units, $byteOffset + $last->end, $last->number, $ended);
    }
}
