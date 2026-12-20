<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Staff\StaffAccountViewPage;

final readonly class StaffListResponse
{
    /**
     * @param list<StaffAccountResponse> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public static function of(StaffAccountViewPage $page, int $number, int $perPage): self
    {
        return new self(array_map(StaffAccountResponse::of(...), $page->items), $page->total, $number, $perPage);
    }
}
