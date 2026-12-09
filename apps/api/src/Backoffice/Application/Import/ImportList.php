<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class ImportList
{
    /**
     * @param list<ImportJob> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }
}
