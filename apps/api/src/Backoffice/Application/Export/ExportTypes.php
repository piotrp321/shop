<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * The grids that can be exported, as the modules define them (adapter over the ExportSource port of the modules).
 */
interface ExportTypes
{
    /**
     * @return list<string> every type, in a stable order
     */
    public function types(): array;

    /**
     * The permission of PermissionCatalog of the type; null for an unknown type.
     */
    public function attribute(string $type): ?string;

    /** The start of the file name, e.g. `produkty`. */
    public function fileName(string $type): string;

    /**
     * How long the job and its file are kept (docs/features/csv-transfer/spec.md, R2), as a relative date of
     * DateTimeImmutable::modify(), e.g. `+1 year`.
     */
    public function retention(string $type): string;

    /**
     * Checks the filters with the rules of the grid.
     *
     * @param array<array-key, mixed> $filters as sent
     *
     * @return list<string> the filters in Polish, for the tab
     *
     * @throws InvalidExportFilters
     * @throws ExportFilterNotFound
     */
    public function check(string $type, array $filters): array;
}
