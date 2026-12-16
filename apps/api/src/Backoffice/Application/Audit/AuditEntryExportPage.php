<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

final readonly class AuditEntryExportPage
{
    /**
     * @param list<AuditEntryView>  $items
     * @param array<string, string> $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
