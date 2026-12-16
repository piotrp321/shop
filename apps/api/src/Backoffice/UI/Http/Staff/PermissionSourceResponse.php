<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Where an effective permission comes from.', required: ['type'])]
final readonly class PermissionSourceResponse
{
    public function __construct(
        #[OA\Property(enum: ['role', 'direct', 'superadmin'])]
        public string $type,
        #[OA\Property(description: 'For `role`.', format: 'uuid')]
        public ?string $roleId = null,
        #[OA\Property(description: 'For `role`.')]
        public ?string $roleName = null,
    ) {
    }
}
