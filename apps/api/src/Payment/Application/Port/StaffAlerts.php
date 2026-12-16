<?php

declare(strict_types=1);

namespace App\Payment\Application\Port;

/**
 * Tells the staff who make refunds that a payment requires one, in
 * the transaction of the change (its adapter writes the notification of Backoffice, so Payment does not depend on it).
 */
interface StaffAlerts
{
    public function refundRequired(string $paymentId, \DateTimeImmutable $requiredAt): void;
}
