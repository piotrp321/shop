<?php

declare(strict_types=1);

namespace App\Customer\Infrastructure;

use App\Customer\Application\Port\Clock;

final readonly class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.time());
    }
}
