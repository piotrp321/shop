<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleMemberPage;

final readonly class RoleMemberListResponse
{
    /**
     * @param list<RoleMemberResponse> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $perPage,
    ) {
    }

    public static function of(RoleMemberPage $page, int $number, int $perPage): self
    {
        return new self(array_map(RoleMemberResponse::of(...), $page->items), $page->total, $number, $perPage);
    }
}
