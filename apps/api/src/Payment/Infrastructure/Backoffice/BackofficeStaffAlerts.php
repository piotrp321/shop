<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Backoffice;

use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use App\Payment\Application\Port\StaffAlerts;

/** The alerts of Payment as panel notifications of Backoffice (its Application port), in the caller's transaction. */
final readonly class BackofficeStaffAlerts implements StaffAlerts
{
    public function __construct(private StaffNotifications $notifications)
    {
    }

    public function refundRequired(string $paymentId, \DateTimeImmutable $requiredAt): void
    {
        $this->notifications->notify(StaffNotification::forStaff(NotificationType::RefundRequired, $paymentId, $requiredAt));
    }
}
