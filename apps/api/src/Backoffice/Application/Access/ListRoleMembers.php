<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * A page of the members of a role, by username; the search matches the username, the names and the e-mail address.
 */
final readonly class ListRoleMembers
{
    public function __construct(
        public string $roleId,
        public AccessActor $actor,
        public ?string $search,
        public int $page,
        public int $perPage,
    ) {
    }
}
