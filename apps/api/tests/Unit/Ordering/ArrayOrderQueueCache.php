<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Application\Port\OrderQueueCache;
use App\Shared\Domain\BoundedCount;

/**
 * Keeps every count until the test ends, like the pool within its lifetime.
 */
final class ArrayOrderQueueCache implements OrderQueueCache
{
    /** @var array<string, BoundedCount> */
    public array $counts = [];

    public function get(string $queue, \Closure $count): BoundedCount
    {
        return $this->counts[$queue] ??= $count();
    }
}
