<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

final readonly class ExportList
{
    /**
     * @param list<ExportJob> $items
     */
    public function __construct(
        public array $items,
        public ?string $next,
    ) {
    }
}
