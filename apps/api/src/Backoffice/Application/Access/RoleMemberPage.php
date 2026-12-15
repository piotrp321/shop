<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * A page of the members of a role.
 */
final readonly class RoleMemberPage
{
    /**
     * @param list<RoleMember> $items
     */
    public function __construct(
        public array $items,
        public int $total,
    ) {
    }
}
