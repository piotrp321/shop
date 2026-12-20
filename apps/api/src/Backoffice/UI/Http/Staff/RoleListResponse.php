<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleView;

final readonly class RoleListResponse
{
    /**
     * @param list<RoleResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }

    /**
     * @param list<RoleView> $roles
     */
    public static function of(array $roles): self
    {
        return new self(array_map(RoleResponse::of(...), $roles));
    }
}
