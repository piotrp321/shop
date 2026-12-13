<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

final readonly class NotificationView
{
    public function __construct(
        public string $id,
        public NotificationType $type,
        public string $subjectId,
        public ?string $label,
        public \DateTimeImmutable $occurredAt,
        public bool $read,
    ) {
    }
}
