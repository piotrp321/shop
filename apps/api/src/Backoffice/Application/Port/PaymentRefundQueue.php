<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Shared\Domain\BoundedCount;

/**
 * The refunds of payments to do, from the module that owns the payments (its adapter implements this port, so
 * Backoffice does not depend on it).
 */
interface PaymentRefundQueue
{
    public function pending(): BoundedCount;
}
