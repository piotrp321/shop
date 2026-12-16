<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

use App\Shared\Domain\BoundedCount;

final readonly class AuditEntryPage
{
    /**
     * @param list<AuditEntryView> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?BoundedCount $total,
    ) {
    }
}
