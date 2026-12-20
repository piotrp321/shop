<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

final readonly class UnreadNotificationsResponse
{
    public function __construct(
        public int $unread,
    ) {
    }
}
