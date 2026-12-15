<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

/**
 * Removes every role, every assignment, every direct permission and the history of access, for backoffice:seed-demo,
 * and writes the demo access in the same transaction: a failure leaves the access as it was.
 */
interface StaffAccessReset
{
    /**
     * @param callable(): void $seed
     */
    public function reset(callable $seed): void;
}
