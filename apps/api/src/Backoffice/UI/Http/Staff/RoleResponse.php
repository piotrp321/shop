<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleView;

final readonly class RoleResponse
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public array $permissions,
        public int $memberCount,
        public int $version,
        public string $createdAt,
        public string $updatedAt,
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
