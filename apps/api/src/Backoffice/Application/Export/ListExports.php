<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * A page of the export jobs from the newest (P2): of one staff member, or of everyone (the list of a staff member with
 * system.transfers.view_all without the author filter), only of the given types (U3).
 */
final readonly class ListExports
{
    /**
     * @param list<string> $types
     */
    public function __construct(
        public ?string $staffId,
        public array $types,
        public ?string $after,
        public int $perPage,
        public ?string $status = null,
    ) {
    }
}
