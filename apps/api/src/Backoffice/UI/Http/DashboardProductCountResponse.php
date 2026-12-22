<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

final readonly class DashboardProductCountResponse
{
    public function __construct(
        public int $value,
        public bool $estimated = true,
    ) {
    }
}
