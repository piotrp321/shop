<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * The clock of the time limits and measured durations of the tests, in seconds: monotonic (hrtime), so it counts only
 * the time the processes could run. The wall clock (microtime) of the Docker VM stands still while the host sleeps and
 * is set forward when it wakes, so a deadline on it expires at once after a wake (MonotonicTimeInTestsTest).
 */
final class Monotonic
{
    public static function seconds(): float
    {
        return hrtime(true) / 1e9;
    }
}
