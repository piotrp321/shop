<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * The changes of the access of a role or a staff member, newest first, older than the cursor.
 */
final readonly class GetAccessHistory
{
    public function __construct(
        public string $subjectType,
        public string $subjectId,
        public ?string $before,
        public int $limit,
    ) {
    }
}
