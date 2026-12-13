<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

/**
 * The group notification types the current staff member sees: those whose subject the voter of its owner lets them act
 * on. Own notifications need no audience.
 */
interface NotificationAudience
{
    /** @return list<NotificationType> */
    public function groupTypes(): array;
}
