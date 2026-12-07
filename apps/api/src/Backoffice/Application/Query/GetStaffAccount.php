<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

final readonly class GetStaffAccount
{
    public function __construct(
        public string $id,
    ) {
    }
}
