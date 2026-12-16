<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Access\AccessActor;

/**
 * A page of the staff accounts, by username; the search matches the username, the names and the e-mail address.
 */
final readonly class ListStaffAccounts
{
    public function __construct(
        public ?string $search,
        public int $page,
        public int $perPage,
        public AccessActor $actor,
    ) {
    }
}
