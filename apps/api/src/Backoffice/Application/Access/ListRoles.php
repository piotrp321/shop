<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Every role with the number of its members, by name.
 */
final readonly class ListRoles
{
    public function __construct(
        public AccessActor $actor,
    ) {
    }
}
