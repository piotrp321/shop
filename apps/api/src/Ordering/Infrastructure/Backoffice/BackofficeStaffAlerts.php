<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Backoffice;

use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use App\Ordering\Application\Port\StaffAlerts;

/** The alerts of Ordering as panel notifications of Backoffice (its Application port), in the caller's transaction. */
final readonly class BackofficeStaffAlerts implements StaffAlerts
{
    public function __construct(private StaffNotifications $notifications)
    {
    }

    public function returnRequestSubmitted(string $requestId, string $requestNumber, \DateTimeImmutable $submittedAt): void
    {
        $this->notifications->notify(StaffNotification::forStaff(NotificationType::ReturnRequestSubmitted, $requestId, $submittedAt, $requestNumber));
    }
}
