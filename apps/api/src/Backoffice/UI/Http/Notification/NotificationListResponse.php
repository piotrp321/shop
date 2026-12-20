<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

final readonly class NotificationListResponse
{
    /**
     * @param list<NotificationResponse> $items
     */
    public function __construct(
        public array $items,
        public int $unread,
        public ?string $next,
    ) {
    }
}
