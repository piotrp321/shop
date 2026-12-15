<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use App\Backoffice\Application\Notification\NotificationView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A panel notification; the panel words it and links it by its type and subject.')]
final readonly class NotificationResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(enum: ['review_pending', 'return_request_submitted', 'refund_required', 'export_finished', 'export_failed', 'export_cancelled', 'import_awaiting_approval', 'import_finished', 'import_finished_with_errors', 'import_failed', 'import_cancelled'])]
        public string $type,
        #[OA\Property(description: 'The review, return request, payment, export or import the notification is about.', format: 'uuid')]
        public string $subjectId,
        #[OA\Property(description: 'A short name of the subject (the number of a return request, the type of an export or import), null when none.', example: 'R-105039/1')]
        public ?string $label,
        #[OA\Property(format: 'date-time')]
        public string $occurredAt,
        public bool $read,
    ) {
    }

    public static function of(NotificationView $view): self
    {
        return new self($view->id, $view->type->value, $view->subjectId, $view->label, $view->occurredAt->format(\DateTimeInterface::ATOM), $view->read);
    }
}
