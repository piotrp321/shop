<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A role of the staff (docs/features/staff-rbac/spec.md).')]
final readonly class RoleResponse
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(example: 'Obsługa klienta')]
        public string $name,
        #[OA\Property(description: 'Empty for none.', example: 'Zamówienia, zwroty i klienci.')]
        public string $description,
        #[OA\Property(description: 'Keys of `GET /permissions`, in the order of the catalog.', type: 'array', items: new OA\Items(type: 'string'))]
        public array $permissions,
        #[OA\Property(description: 'The staff members with the role.', minimum: 0)]
        public int $memberCount,
        #[OA\Property(description: 'Sent back as `expectedVersion` with a change.', minimum: 1)]
        public int $version,
        #[OA\Property(format: 'date-time')]
        public string $createdAt,
        #[OA\Property(format: 'date-time')]
        public string $updatedAt,
        #[OA\Property(description: 'The staff member of the request may change and delete the role and its members (permission `staff.roles.manage` and the dominance over the role).')]
        public bool $canManage,
    ) {
    }

    public static function of(RoleView $view): self
    {
        $role = $view->role;

        return new self(
            $role->id,
            $role->name,
            $role->description,
            $role->permissions,
            $role->memberCount,
            $role->version,
            $role->createdAt->format(\DATE_RFC3339),
            $role->updatedAt->format(\DATE_RFC3339),
            $view->canManage,
        );
    }
}
