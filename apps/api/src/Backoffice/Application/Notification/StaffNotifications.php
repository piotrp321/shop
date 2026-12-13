<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

/**
 * Writes a panel notification in the transaction of the caller, so it exists exactly when the change it tells of does.
 * Other modules call it through an adapter of their own port (their Infrastructure), like the queues of the dashboard.
 */
interface StaffNotifications
{
    /** Writing the same occurrence again changes nothing. */
    public function notify(StaffNotification $notification): void;
}
