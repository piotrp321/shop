<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * A role as stored: a closed set of permissions (keys of PermissionCatalog) with a name, a description and a version.
 */
final readonly class Role
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public array $permissions,
        public int $version,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
        public int $memberCount = 0,
    ) {
    }

    /**
     * @return array{name: string, description: string, permissions: list<string>}
     */
    public function snapshot(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'permissions' => $this->permissions];
    }
}
