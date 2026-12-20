<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

final readonly class PermissionGroupResponse
{
    /**
     * @param list<PermissionResponse> $permissions
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $permissions,
    ) {
    }
}
