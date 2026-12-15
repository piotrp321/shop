<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Access\AccessActor;

final readonly class GetStaffAccount
{
    public function __construct(
        public string $id,
        public AccessActor $actor,
    ) {
    }
}
