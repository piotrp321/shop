<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Creates a role (docs/features/staff-rbac/spec.md); the caller chose the UUID.
 */
final readonly class CreateRole
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $id,
        public AccessActor $actor,
        public string $name,
        public string $description,
        public array $permissions,
    ) {
    }
}
