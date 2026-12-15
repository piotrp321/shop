<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Shared\Domain\BoundedCount;

/**
 * The documents that KSeF rejected, from the module that owns the documents (its adapter implements this port, so
 * Backoffice does not depend on it).
 */
interface KsefRejectionQueue
{
    public function rejected(): BoundedCount;
}
