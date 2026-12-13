<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Backoffice;

use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use App\Review\Application\Port\StaffAlerts;

/** The alerts of Review as panel notifications of Backoffice (its Application port), in the caller's transaction. */
final readonly class BackofficeStaffAlerts implements StaffAlerts
{
    public function __construct(private StaffNotifications $notifications)
    {
    }

    public function reviewPending(string $reviewId, \DateTimeImmutable $submittedAt): void
    {
        $this->notifications->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $reviewId, $submittedAt));
    }
}
