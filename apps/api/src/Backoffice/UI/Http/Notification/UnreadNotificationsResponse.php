<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The unread counter of the bell.')]
final readonly class UnreadNotificationsResponse
{
    public function __construct(
        #[OA\Property(description: 'Unread notifications, up to 100 (the panel shows "99+" above 99).', minimum: 0, maximum: 100)]
        public int $unread,
    ) {
    }
}
