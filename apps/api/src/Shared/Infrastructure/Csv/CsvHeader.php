<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Csv;

/**
 * The header of an import file: the read columns with their positions in a record, the number of its cells and the
 * byte where the first record starts.
 */
final readonly class CsvHeader
{
    /**
     * @param array<string, int> $positions by column name, in the order of the header
     */
    public function __construct(
        public array $positions,
        public int $width,
        public int $end,
    ) {
    }

    /**
     * @return list<string> the read columns, in the order of the header
     */
    public function columns(): array
    {
        return array_keys($this->positions);
    }

    /**
     * @return array{positions: array<string, int>, width: int, end: int}
     */
    public function toArray(): array
    {
        return ['positions' => $this->positions, 'width' => $this->width, 'end' => $this->end];
    }

    /**
     * @param array<array-key, mixed> $stored as toArray() wrote it
     */
    public static function fromArray(array $stored): self
    {
        $positions = $stored['positions'] ?? null;
        \assert(\is_array($positions) && \is_int($stored['width'] ?? null) && \is_int($stored['end'] ?? null));
        /** @var array<string, int> $positions */

        return new self($positions, $stored['width'], $stored['end']);
    }
}
