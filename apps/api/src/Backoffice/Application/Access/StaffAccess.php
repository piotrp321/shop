<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * The access of a staff member as stored: their roles and their direct permissions, with the version of both (0: no
 * change of their access yet).
 */
final readonly class StaffAccess
{
    /**
     * @param list<string> $roleIds
     * @param list<string> $permissions the direct ones
     */
    public function __construct(
        public string $staffId,
        public array $roleIds,
        public array $permissions,
        public int $version,
    ) {
    }

    public static function none(string $staffId): self
    {
        return new self($staffId, [], [], 0);
    }
}
