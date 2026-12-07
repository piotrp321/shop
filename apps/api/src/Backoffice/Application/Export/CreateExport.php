<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * Creates an export job of a grid with its filters (E1) for the staff member; the caller has checked the permission of
 * the type (U1). The id comes from the caller.
 */
final readonly class CreateExport
{
    /**
     * @param array<array-key, mixed> $filters as sent
     */
    public function __construct(
        public string $id,
        public string $type,
        public array $filters,
        public string $staffId,
        public string $staffName,
    ) {
    }
}
