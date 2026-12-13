<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Notification;

use App\Backoffice\Application\Notification\NotificationInbox;
use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\NotificationView;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The notifications through DBAL (CLAUDE.md, exceptions to records): a write joins the transaction of the caller with
 * `ON CONFLICT DO NOTHING`, so a repeated occurrence neither duplicates nor breaks it; the reads of a member are rows
 * of their own, written with `INSERT … SELECT` over what they see, so "mark all" covers only committed notifications.
 */
final readonly class DbalStaffNotifications implements StaffNotifications, NotificationInbox
{
    /** Who sees a row: its recipient, or a member let in to its group type. */
    private const string VISIBLE = 'n.occurred_at > :since AND (n.recipient_staff_id = :staff OR (n.recipient_staff_id IS NULL AND n.type IN (:types)))';

    public function __construct(private Connection $connection, private ClockInterface $clock)
    {
    }

    public function notify(StaffNotification $notification): void
    {
        $this->connection->executeStatement(
            'INSERT INTO backoffice_notification (id, type, subject_id, occurred_at, recipient_staff_id, label) VALUES (:id, :type, :subject, :at, :recipient, :label) ON CONFLICT (type, subject_id, occurred_at) DO NOTHING',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'type' => $notification->type->value,
                'subject' => $notification->subjectId,
                // With its microseconds: DBAL's datetimetz type keeps whole seconds, which would merge two occurrences of one
                // second into one (the unique key is the moment of the occurrence).
                'at' => $notification->occurredAt->format('Y-m-d H:i:s.uP'),
                'recipient' => $notification->recipientStaffId,
                'label' => $notification->label,
            ],
        );
    }

    public function recent(string $staffId, array $types, int $limit, ?string $before = null): array
    {
        $after = '';
        $parameters = $this->visible($staffId, $types) + ['limit' => $limit];
        if (null !== $before) {
            $after = ' AND (n.occurred_at, n.id) < (SELECT b.occurred_at, b.id FROM backoffice_notification b WHERE b.id = :before)';
            $parameters['before'] = $before;
        }

        /** @var list<array{id: string, type: string, subject_id: string, label: string|null, occurred_at: string, read: bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT n.id, n.type, n.subject_id, n.label, n.occurred_at, r.staff_id IS NOT NULL AS read FROM backoffice_notification n '
            .'LEFT JOIN backoffice_notification_read r ON r.notification_id = n.id AND r.staff_id = :staff '
            .'WHERE '.self::VISIBLE.$after.' ORDER BY n.occurred_at DESC, n.id DESC LIMIT :limit',
            $parameters,
            self::TYPES,
        );

        return array_map(static fn (array $row): NotificationView => new NotificationView(
            $row['id'],
            NotificationType::from($row['type']),
            $row['subject_id'],
            $row['label'],
            new \DateTimeImmutable($row['occurred_at']),
            $row['read'],
        ), $rows);
    }

    public function unread(string $staffId, array $types): int
    {
        /** @var int|string $count */
        $count = $this->connection->fetchOne(
            'SELECT count(*) FROM (SELECT 1 FROM backoffice_notification n WHERE '.self::VISIBLE
            .' AND NOT EXISTS (SELECT 1 FROM backoffice_notification_read r WHERE r.notification_id = n.id AND r.staff_id = :staff) LIMIT :cap) unread',
            $this->visible($staffId, $types) + ['cap' => self::UNREAD_CAP],
            self::TYPES,
        );

        return (int) $count;
    }

    public function markRead(string $staffId, array $types, string $id): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }
        $visible = (bool) $this->connection->fetchOne(
            'SELECT 1 FROM backoffice_notification n WHERE n.id = :id AND '.self::VISIBLE,
            $this->visible($staffId, $types) + ['id' => $id],
            self::TYPES,
        );
        if ($visible) {
            $this->connection->executeStatement(
                'INSERT INTO backoffice_notification_read (notification_id, staff_id) VALUES (:id, :staff) ON CONFLICT DO NOTHING',
                ['id' => $id, 'staff' => $staffId],
            );
        }

        return $visible;
    }

    public function markAllRead(string $staffId, array $types): void
    {
        $this->connection->executeStatement(
            'INSERT INTO backoffice_notification_read (notification_id, staff_id) SELECT n.id, :staff FROM backoffice_notification n WHERE '.self::VISIBLE.' ON CONFLICT DO NOTHING',
            $this->visible($staffId, $types),
            self::TYPES,
        );
    }

    public function purgeExpired(\DateTimeImmutable $now): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM backoffice_notification WHERE occurred_at <= :since',
            // A day later than the reads stop showing it: a notification a request still sees is never deleted under
            // it, so marking it read never meets a missing row (the key of the read).
            ['since' => self::since($now)->modify('-1 day')],
            ['since' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    private const array TYPES = ['types' => ArrayParameterType::STRING, 'since' => Types::DATETIMETZ_IMMUTABLE];

    /**
     * @param list<NotificationType> $types
     *
     * @return array{staff: string, types: list<string>, since: \DateTimeImmutable}
     */
    private function visible(string $staffId, array $types): array
    {
        // IN () is no valid SQL: a member of no group type matches a type no row has.
        $values = [] === $types ? [''] : array_map(static fn (NotificationType $type): string => $type->value, $types);

        return ['staff' => $staffId, 'types' => $values, 'since' => self::since($this->clock->now())];
    }

    private static function since(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(\sprintf('-%d days', NotificationInbox::RETENTION_DAYS));
    }
}
