<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * Tells the staff who decide return requests that a customer submitted one, in
 * the transaction of the change (its adapter writes the notification of Backoffice, so Ordering does not depend on it).
 */
interface StaffAlerts
{
    public function returnRequestSubmitted(string $requestId, string $requestNumber, \DateTimeImmutable $submittedAt): void;
}
