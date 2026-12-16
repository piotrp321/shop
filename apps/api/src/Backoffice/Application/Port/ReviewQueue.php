<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Shared\Domain\BoundedCount;

/**
 * The reviews waiting for moderation, from the module that owns the reviews (its adapter implements this port, so
 * Backoffice does not depend on it).
 */
interface ReviewQueue
{
    public function pending(): BoundedCount;
}
