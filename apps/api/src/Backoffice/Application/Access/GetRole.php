<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * One role.
 */
final readonly class GetRole
{
    public function __construct(
        public string $id,
        public AccessActor $actor,
    ) {
    }
}
