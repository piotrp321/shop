<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryPage;
use App\Shared\UI\Http\BoundedCountResponse;

final readonly class AuditEntryListResponse
{
    /**
     * @param list<AuditEntryResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?BoundedCountResponse $total,
    ) {
    }

    public static function of(AuditEntryPage $page): self
    {
        return new self(array_map(AuditEntryResponse::of(...), $page->items), $page->nextCursor, BoundedCountResponse::ofNullable($page->total));
    }
}
