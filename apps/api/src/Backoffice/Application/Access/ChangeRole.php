<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Changes a role as the panel saw it at the version given.
 */
final readonly class ChangeRole
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $id,
        public AccessActor $actor,
        public int $expectedVersion,
        public string $name,
        public string $description,
        public array $permissions,
    ) {
    }
}
