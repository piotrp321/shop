<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

final readonly class PermissionSourceResponse
{
    public function __construct(
        public string $type,
        public ?string $roleId = null,
        public ?string $roleName = null,
    ) {
    }
}
