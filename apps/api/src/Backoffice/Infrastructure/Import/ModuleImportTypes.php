<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Backoffice\Application\Import\ImportTypes;
use App\Backoffice\Application\Import\InvalidImportFile;
use App\Shared\Infrastructure\Csv\CsvFile;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Csv\CsvHeader;
use App\Shared\Infrastructure\Csv\InvalidCsvFile;
use App\Shared\Infrastructure\Import\ImportApplier;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The types of import from the appliers the modules register (`app.import_applier`).
 */
final readonly class ModuleImportTypes implements ImportTypes
{
    private const string HEADER_TOO_LONG = 'Nagłówek pliku jest za długi albo plik nie ma wierszy danych.';
    private const string PAIR_MISSING = 'Kolumna %s wymaga kolumny %s.';

    /** @var array<string, ImportApplier> */
    private array $appliers;

    /**
     * @param iterable<ImportApplier> $appliers
     */
    public function __construct(
        #[AutowireIterator(ImportApplier::TAG)]
        iterable $appliers,
    ) {
        $byType = [];
        foreach ($appliers as $applier) {
            $byType[$applier->type()] = $applier;
        }
        $this->appliers = $byType;
    }

    public function types(): array
    {
        return array_keys($this->appliers);
    }

    public function attribute(string $type): ?string
    {
        return ($this->appliers[$type] ?? null)?->attribute();
    }

    public function header(string $type, $stream, bool $whole): array
    {
        $applier = $this->applier($type);
        try {
            $header = CsvFile::header($stream, $applier->required(), $applier->optional(), $applier->descriptive());
        } catch (InvalidCsvFile $invalid) {
            throw new InvalidImportFile($invalid->getMessage(), previous: $invalid);
        }
        // A header that reaches the end of the read start of a longer file may be cut: its columns are not known.
        if (!$whole && feof($stream)) {
            throw new InvalidImportFile(self::HEADER_TOO_LONG);
        }
        $columns = $header->columns();
        foreach ($applier->pairs() as [$one, $other]) {
            $hasOne = \in_array($one, $columns, true);
            if ($hasOne !== \in_array($other, $columns, true)) {
                throw new InvalidImportFile(\sprintf(self::PAIR_MISSING, $hasOne ? $one : $other, $hasOne ? $other : $one));
            }
        }

        return $header->toArray();
    }

    /**
     * @param array<array-key, mixed> $header
     */
    public function dataOffset(array $header): int
    {
        return CsvHeader::fromArray($header)->end;
    }

    public function template(string $type): string
    {
        $file = fopen('php://memory', 'w+');
        \assert(false !== $file);
        fwrite($file, CsvFormat::BOM);
        foreach ($this->applier($type)->template() as $row) {
            CsvFormat::writeRow($file, $row);
        }
        rewind($file);
        $content = stream_get_contents($file);
        fclose($file);
        \assert(false !== $content);

        return $content;
    }

    public function templateName(string $type): string
    {
        return $this->applier($type)->fileName().'-szablon.csv';
    }

    public function reportName(string $type): string
    {
        return $this->applier($type)->fileName().'-bledy.csv';
    }

    public function applier(string $type): ImportApplier
    {
        return $this->appliers[$type] ?? throw new \InvalidArgumentException(\sprintf('No import applier of the type "%s".', $type));
    }
}
