<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use App\Backoffice\Application\Notification\NotificationView;

final readonly class NotificationResponse
{
    public function __construct(
        public string $id,
        public string $type,
        public string $subjectId,
        public ?string $label,
        public string $occurredAt,
        public bool $read,
    ) {
    }

    public static function of(NotificationView $view): self
    {
        return new self($view->id, $view->type->value, $view->subjectId, $view->label, $view->occurredAt->format(\DateTimeInterface::ATOM), $view->read);
    }
}
