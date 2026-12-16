<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

/**
 * The notifications a staff member sees: the own ones and those of the given group types (the ones the voters let
 * them in, NotificationAudience), from the last RETENTION_DAYS days. Every method filters by both, so a member never
 * reads or marks a notification they do not see.
 */
interface NotificationInbox
{
    public const int RETENTION_DAYS = 30;

    /** The cap of the unread counter: above it the panel shows "99+". */
    public const int UNREAD_CAP = 100;

    /**
     * Newest first; `$before` is the id of the last notification of the previous page.
     *
     * @param list<NotificationType> $types
     *
     * @return list<NotificationView>
     */
    public function recent(string $staffId, array $types, int $limit, ?string $before = null): array;

    /**
     * Up to UNREAD_CAP.
     *
     * @param list<NotificationType> $types
     */
    public function unread(string $staffId, array $types): int;

    /** Marks every notification committed before the statement: one committed later stays unread. */
    public function markAllRead(string $staffId): void;

    /** Removes the notifications older than the retention; returns how many. */
    public function purgeExpired(\DateTimeImmutable $now): int;
}
