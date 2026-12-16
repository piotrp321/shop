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
 * `ON CONFLICT DO NOTHING`, so a repeated occurrence neither duplicates nor breaks it, and keeps the id of its
 * transaction. What a member read is one mark holding the snapshot of their last "mark all": a notification is under it
 * when its transaction had committed before the snapshot: neither the moment nor the order of transaction ids is the order of commits, so one
 * committed after "mark all" stays unread.
 */
final readonly class DbalStaffNotifications implements StaffNotifications, NotificationInbox
{
    /** Who sees a row: its recipient, or a member let in to its group type. */
    private const string VISIBLE = 'n.occurred_at > :since AND (n.recipient_staff_id = :staff OR (n.recipient_staff_id IS NULL AND n.type IN (:types)))';

    /** The first key of the advisory lock of a member's mark (pg_advisory_xact_lock(int, int)); the second hashes the member. */
    public const int MARK_LOCK_NAMESPACE = 0x424E; // "BN"

    private const string MARK = 'LEFT JOIN backoffice_notification_read_mark m ON m.staff_id = :staff';

    /**
     * The row is under mark `m`: committed before its snapshot, or written by the marking transaction itself (which in
     * the application never writes notifications; a test writes both in one transaction).
     */
    private const string UNDER_MARK = 'COALESCE(m.xact_id = n.xact_id OR pg_visible_in_snapshot(n.xact_id::text::xid8, m.read_snapshot::pg_snapshot), false)';

    public function __construct(private Connection $connection, private ClockInterface $clock)
    {
    }

    public function notify(StaffNotification $notification): void
    {
        $this->connection->executeStatement(
            'INSERT INTO backoffice_notification (id, type, subject_id, occurred_at, recipient_staff_id, label, xact_id) VALUES (:id, :type, :subject, :at, :recipient, :label, pg_current_xact_id()::text::bigint) ON CONFLICT (type, subject_id, occurred_at) DO NOTHING',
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
            'SELECT n.id, n.type, n.subject_id, n.label, n.occurred_at, '.self::UNDER_MARK.' AS read FROM backoffice_notification n '
            .self::MARK.' WHERE '.self::VISIBLE.$after.' ORDER BY n.occurred_at DESC, n.id DESC LIMIT :limit',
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
            // An index range from the oldest transaction the mark may not cover (the xmin of its snapshot): after "mark
            // all" it reads only what was written since.
            'SELECT count(*) FROM (SELECT 1 FROM backoffice_notification n '.self::MARK.' WHERE '.self::VISIBLE
            .' AND n.xact_id >= COALESCE(pg_snapshot_xmin(m.read_snapshot::pg_snapshot)::text::bigint, 0)'
            .' AND NOT '.self::UNDER_MARK.' LIMIT :cap) unread',
            $this->visible($staffId, $types) + ['cap' => self::UNREAD_CAP],
            self::TYPES,
        );

        return (int) $count;
    }

    public function markAllRead(string $staffId): void
    {
        $this->connection->transactional(static function (Connection $connection) use ($staffId): void {
            // Marks of one member one at a time (others, and the writes of notifications, never wait). The snapshot is
            // taken by the next statement, after the lock: under READ COMMITTED it sees the mark committed before, so
            // the mark only moves forward. Comparing snapshots instead cannot order two with the same xmax.
            $connection->executeStatement(
                'SELECT pg_advisory_xact_lock(CAST(:namespace AS int), hashtext(:staff))',
                ['namespace' => self::MARK_LOCK_NAMESPACE, 'staff' => $staffId],
            );
            $connection->executeStatement(
                'INSERT INTO backoffice_notification_read_mark (staff_id, read_snapshot, xact_id) VALUES (:staff, pg_current_snapshot()::text, pg_current_xact_id()::text::bigint) '
                .'ON CONFLICT (staff_id) DO UPDATE SET read_snapshot = EXCLUDED.read_snapshot, xact_id = EXCLUDED.xact_id',
                ['staff' => $staffId],
            );
        });
    }

    public function purgeExpired(\DateTimeImmutable $now): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM backoffice_notification WHERE occurred_at <= :since',
            // A day later than the reads stop showing it: a notification a request still sees is never deleted under it.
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
