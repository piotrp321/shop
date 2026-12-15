<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

/**
 * Removes every role, every assignment, every direct permission and the history of access, for backoffice:seed-demo.
 */
interface StaffAccessReset
{
    public function reset(): void;
}
