<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class ListImports
{
    /**
     * @param string|null  $staffId only this staff member's jobs; null: everyone's
     * @param list<string> $types   only these types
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
