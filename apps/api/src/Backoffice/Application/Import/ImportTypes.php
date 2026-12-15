<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

/**
 * The types of import the modules register, and what Backoffice needs of them before a batch runs.
 */
interface ImportTypes
{
    /**
     * @return list<string>
     */
    public function types(): array;

    /** The permission of PermissionCatalog of the type, null for an unknown type. */
    public function attribute(string $type): ?string;

    /**
     * Reads the header of a file of the type (I1, F5).
     *
     * @param resource $stream the first bytes of the file
     *
     * @return array<string, mixed> the header to store with the job
     *
     * @throws InvalidImportFile
     */
    public function header(string $type, $stream, bool $whole): array;

    /**
     * The first byte of the records after the stored header.
     *
     * @param array<array-key, mixed> $header as header() returned it
     */
    public function dataOffset(array $header): int;

    /** The template of the type (I14), as a file. */
    public function template(string $type): string;

    /** The name of the template file, e.g. `ceny-szablon.csv`. */
    public function templateName(string $type): string;
}
