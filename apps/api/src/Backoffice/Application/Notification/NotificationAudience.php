<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

/**
 * The group notification types the current staff member sees: those whose subject their permissions let them act on
 * (the permission of each type: VoterNotificationAudience). Own notifications need no audience.
 */
interface NotificationAudience
{
    /** @return list<NotificationType> */
    public function groupTypes(): array;
}
