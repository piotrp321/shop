<?php

declare(strict_types=1);

namespace App\Review\Infrastructure;

use App\Review\Application\Port\Clock;

final readonly class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.time());
    }
}
