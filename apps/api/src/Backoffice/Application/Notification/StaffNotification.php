<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

/**
 * One occurrence of an event for the panel. The same type, subject and moment is one notification however often it
 * is written; a later occurrence about the same subject (a review back in moderation) is a new one.
 */
final readonly class StaffNotification
{
    private function __construct(
        public NotificationType $type,
        public string $subjectId,
        public \DateTimeImmutable $occurredAt,
        public ?string $recipientStaffId,
        public ?string $label,
    ) {
    }

    /** For every staff member with the permission of the type. */
    public static function forStaff(NotificationType $type, string $subjectId, \DateTimeImmutable $occurredAt, ?string $label = null): self
    {
        if ($type->isOwn()) {
            throw new \LogicException('An own notification has a recipient.');
        }

        return new self($type, $subjectId, $occurredAt, null, null === $label ? null : mb_substr($label, 0, 100));
    }

    /** For one staff member only (the author of an export or import). */
    public static function forMember(NotificationType $type, string $subjectId, \DateTimeImmutable $occurredAt, string $staffId, ?string $label = null): self
    {
        if (!$type->isOwn()) {
            throw new \LogicException('A notification for a group has no recipient.');
        }

        return new self($type, $subjectId, $occurredAt, $staffId, null === $label ? null : mb_substr($label, 0, 100));
    }
}
