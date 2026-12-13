<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Notification;

use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Infrastructure\Notification\DbalStaffNotifications;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * The guarantees of the notification table on real connections that commit (the rows are deleted after each test):
 * one row per occurrence, a later occurrence of the same subject is a new one, "mark all" never marks a notification
 * whose transaction was still running, whatever its moment and transaction id.
 */
final class DbalStaffNotificationsTest extends KernelTestCase
{
    private const string STAFF = 'kc-staff-notifications-test';
    private const string OTHER_STAFF = 'kc-staff-notifications-test-other';

    private Connection $writer;
    private Connection $reader;
    /** @var list<string> */
    private array $subjects = [];
    /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} */
    private array $params;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->params = $params;
        $this->writer = DriverManager::getConnection($params, new DbalConfiguration());
        $this->reader = DriverManager::getConnection($params, new DbalConfiguration());
        $this->writer->executeStatement("SET lock_timeout = '10s'");
        $this->reader->executeStatement("SET lock_timeout = '10s'");
    }

    protected function tearDown(): void
    {
        if ($this->writer->isTransactionActive()) {
            $this->writer->rollBack();
        }
        $this->reader->executeStatement('DELETE FROM backoffice_notification_read_mark WHERE staff_id IN (?, ?)', [self::STAFF, self::OTHER_STAFF]);
        foreach ($this->subjects as $subject) {
            $this->reader->executeStatement('DELETE FROM backoffice_notification WHERE subject_id = ?', [$subject]);
        }
        $this->writer->close();
        $this->reader->close();
        parent::tearDown();
    }

    public function testTheSameOccurrenceIsOneNotificationAndALaterOneIsAnother(): void
    {
        $notifications = $this->notifications($this->writer);
        $subject = $this->subject();
        $at = new \DateTimeImmutable('-1 hour');

        $notifications->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $subject, $at));
        $notifications->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $subject, $at));
        self::assertSame(1, $this->rows($subject));

        $notifications->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $subject, $at->modify('+1 millisecond')));
        self::assertSame(2, $this->rows($subject));
    }

    public function testThePurgeKeepsADayPastTheRetention(): void
    {
        $notifications = $this->notifications($this->writer);
        $now = new \DateTimeImmutable();
        $hidden = $this->subject();
        $expired = $this->subject();
        $notifications->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $hidden, $now->modify('-30 days -1 hour')));
        $notifications->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $expired, $now->modify('-31 days -1 minute')));

        $notifications->purgeExpired($now);

        self::assertSame(1, $this->rows($hidden), 'not shown any more, but kept for a day');
        self::assertSame(0, $this->rows($expired));
    }

    public function testMarkAllLeavesUnreadANotificationCommittedAfterIt(): void
    {
        $types = [NotificationType::ReviewPending];
        $seen = $this->subject();
        $late = $this->subject();
        $this->notifications($this->writer)->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $seen, new \DateTimeImmutable('-2 minutes')));

        // A transaction writes a notification of an earlier moment and is still running while the member marks all.
        $this->writer->beginTransaction();
        $this->notifications($this->writer)->notify(StaffNotification::forStaff(NotificationType::ReviewPending, $late, new \DateTimeImmutable('-5 minutes')));
        $inbox = $this->notifications($this->reader);
        $inbox->markAllRead(self::STAFF);
        $this->writer->commit();

        $read = [];
        foreach ($inbox->recent(self::STAFF, $types, 50) as $view) {
            if (\in_array($view->subjectId, [$seen, $late], true)) {
                $read[$view->subjectId] = $view->read;
            }
        }
        self::assertSame([$seen => true, $late => false], [$seen => $read[$seen], $late => $read[$late]]);
        self::assertSame(1, $inbox->unread(self::STAFF, $types));
    }

    public function testTheMarkCoversWhatWasCommittedBeforeItAndOwnOnesAfterARoleIsLost(): void
    {
        $admin = [NotificationType::ReviewPending];
        $inbox = $this->notifications($this->reader);
        $this->notify(NotificationType::ReviewPending, '-3 minutes');
        $this->notifications($this->writer)->notify(StaffNotification::forMember(NotificationType::ExportFinished, $this->subject(), new \DateTimeImmutable('-2 minutes'), self::STAFF));

        $inbox->markAllRead(self::STAFF);
        $this->notify(NotificationType::ReviewPending, '-1 minute');

        self::assertSame(1, $inbox->unread(self::STAFF, $admin), 'only the one written after the mark');
        self::assertSame(0, $inbox->unread(self::STAFF, []), 'own ones stay read after the role is lost');
    }

    /**
     * The race of two "mark all" of one member: the second waits for the first and takes its snapshot only after it,
     * so a notification committed while it waited is covered and the mark never moves back. Neither the writes of
     * notifications nor the mark of another member wait for it.
     */
    public function testASecondMarkWaitsForTheFirstAndTakesItsSnapshotAfterIt(): void
    {
        $types = [NotificationType::ReviewPending];
        $this->notify(NotificationType::ReviewPending, '-3 minutes');

        // The first mark holds the lock of the member in a transaction still running.
        $this->reader->beginTransaction();
        $this->notifications($this->reader)->markAllRead(self::STAFF);

        gc_collect_cycles();
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if (0 === $pid) {
            // The second mark, in a process of its own: it waits for the lock.
            $code = 0;
            try {
                $connection = DriverManager::getConnection($this->params, new DbalConfiguration());
                $connection->executeStatement("SET lock_timeout = '10s'");
                $this->notifications($connection)->markAllRead(self::STAFF);
            } catch (\Throwable) {
                $code = 1;
            }
            posix_kill(posix_getpid(), 0 === $code ? \SIGTERM : \SIGKILL);
        }

        try {
            $this->waitForTheLockOfAnotherProcess();
            // Meanwhile a notification commits, and another member marks: neither waits.
            $this->notify(NotificationType::ReviewPending, '-5 minutes');
            $this->notifications($this->writer)->markAllRead(self::OTHER_STAFF);
            $this->reader->commit();
        } finally {
            // On a failure the child may still wait for the lock of the open transaction.
            if ($this->reader->isTransactionActive()) {
                $this->reader->rollBack();
            }
            $status = 0;
            pcntl_waitpid($pid, $status);
        }
        self::assertIsInt($status);
        self::assertSame(\SIGTERM, pcntl_wtermsig($status), 'the second mark failed');

        self::assertSame(0, $this->notifications($this->reader)->unread(self::STAFF, $types), 'the second snapshot covers what committed while it waited');
    }

    private function waitForTheLockOfAnotherProcess(): void
    {
        $deadline = Monotonic::seconds() + 10.0;
        while (Monotonic::seconds() < $deadline) {
            $waiting = $this->writer->fetchOne(
                "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted AND classid = ?",
                [DbalStaffNotifications::MARK_LOCK_NAMESPACE],
            );
            if (1 === $waiting || '1' === $waiting) {
                return;
            }
            usleep(10_000);
        }
        self::fail('The second mark never waited for the lock.');
    }

    private function notifications(Connection $connection): DbalStaffNotifications
    {
        return new DbalStaffNotifications($connection, new MockClock());
    }

    private function subject(): string
    {
        return $this->subjects[] = Uuid::v7()->toRfc4122();
    }

    private function notify(NotificationType $type, string $ago): string
    {
        $subject = $this->subject();
        $this->notifications($this->writer)->notify(StaffNotification::forStaff($type, $subject, new \DateTimeImmutable($ago)));

        return $subject;
    }

    private function rows(string $subject): int
    {
        return $this->scalar('SELECT count(*) FROM backoffice_notification WHERE subject_id = ?', [$subject]);
    }

    /** @param list<string> $parameters */
    private function scalar(string $sql, array $parameters): int
    {
        $count = $this->reader->fetchOne($sql, $parameters);
        \assert(\is_int($count) || \is_string($count));

        return (int) $count;
    }
}
