<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Deletes a role as the panel saw it at the version given, with its assignments.
 */
final readonly class DeleteRole
{
    public function __construct(
        public string $id,
        public AccessActor $actor,
        public int $expectedVersion,
    ) {
    }
}
