<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure;

use App\Invoicing\Application\Port\Clock;

/**
 * The current time in UTC, to the second.
 */
final readonly class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.time());
    }
}
