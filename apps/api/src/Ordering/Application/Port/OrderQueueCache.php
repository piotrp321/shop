<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Shared\Domain\BoundedCount;

/**
 * The counts of the order queues kept for a while (GetOrderQueuesHandler): the numbers may be up to the lifetime of
 * the cache late. Without the cache (its store unavailable) every count is counted anew.
 */
interface OrderQueueCache
{
    /**
     * @param \Closure(): BoundedCount $count counts the queue when the cache does not have it
     */
    public function get(string $queue, \Closure $count): BoundedCount;
}
