<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

use App\Backoffice\Application\Export\ExportJob;
use App\Backoffice\Application\Export\ExportJobs;
use App\Backoffice\Application\Export\ExportListCursor;
use App\Backoffice\Application\Export\ExportStatus;
use App\Backoffice\Application\Export\TransferAuditEntry;
use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * backoffice_export and backoffice_transfer_audit through DBAL (the records only define the schema). Besides the port of
 * the application it holds the steps of a batch (E7): the claim under a lock of the row in a short transaction, the
 * renewal of the lease and the result as conditional statements on the claim token, so a copy that lost its lease, or a
 * job cancelled meanwhile, never writes over the newer state.
 */
final readonly class DbalExportJobs implements ExportJobs
{
    private const string COLUMNS = 'id, type, staff_id, staff_name, filters, filter_labels, status, created_at, started_at, finished_at, rows, size, error, expires_at, file_name';

    /** The jobs whose written size takes room (R5); a failed or cancelled job has its upload aborted and its object deleted. */
    private const string TAKING_ROOM = "status IN ('pending', 'running', 'completed')";

    /**
     * The size a batch records stays within the room of all files (R5): the other jobs' sizes are read under one lock of
     * all writes of a size, so two batches finishing their parts at once count each other.
     */
    private const string WITHIN_ROOM = 'AND (SELECT coalesce(sum(other.size), 0) FROM backoffice_export other WHERE other.'.self::TAKING_ROOM.' AND other.id <> backoffice_export.id) + ? <= ?';

    public function __construct(
        private Connection $connection,
        private StaffNotifications $notifications,
        #[Autowire(param: 'app.exports.storage_limit')] private int $storageLimit,
    ) {
    }

    public function lockStaff(string $staffId): void
    {
        // Outside a transaction the lock would end with its own statement and guard nothing.
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of the staff member\'s exports needs the transaction of the creation.');
        }
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('backoffice_export:' || ?, 0))", [$staffId]);
    }

    public function activeCount(string $staffId): int
    {
        $count = $this->connection->fetchOne("SELECT count(*) FROM backoffice_export WHERE staff_id = ? AND status IN ('pending', 'running')", [$staffId]);

        return self::int($count);
    }

    public function storageUsed(): int
    {
        return self::int($this->connection->fetchOne('SELECT coalesce(sum(size), 0) FROM backoffice_export WHERE '.self::TAKING_ROOM));
    }

    public function create(string $id, string $type, string $staffId, string $staffName, array $filters, array $filterLabels, string $fileName, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->insert('backoffice_export', [
            'id' => $id,
            'type' => $type,
            'staff_id' => $staffId,
            'staff_name' => $staffName,
            'filters' => json_encode((object) $filters, \JSON_THROW_ON_ERROR),
            'filter_labels' => json_encode($filterLabels, \JSON_THROW_ON_ERROR),
            'status' => ExportStatus::Pending->value,
            'file_name' => $fileName,
            'created_at' => $createdAt,
            'expires_at' => $expiresAt,
            'parts' => '{}',
        ], ['created_at' => Types::DATETIMETZ_IMMUTABLE, 'expires_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    public function find(string $id): ?ExportJob
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM backoffice_export WHERE id = ?', [$id]);

        return false === $row ? null : $this->job($row);
    }

    public function page(?string $staffId, array $types, ?string $status, ?ExportListCursor $after, int $limit): array
    {
        $where = ['type IN (:types)'];
        $parameters = ['types' => $types, 'limit' => $limit];
        $parameterTypes = ['types' => ArrayParameterType::STRING];
        if (null !== $staffId) {
            $where[] = 'staff_id = :staff';
            $parameters['staff'] = $staffId;
        }
        if (null !== $status) {
            $where[] = 'status = :status';
            $parameters['status'] = $status;
        }
        if (null !== $after) {
            $where[] = '(created_at, id) < (:createdAt, :id)';
            $parameters['createdAt'] = $after->createdAt;
            $parameters['id'] = $after->id;
            $parameterTypes['createdAt'] = Types::DATETIMETZ_IMMUTABLE;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM backoffice_export WHERE '.implode(' AND ', $where).' ORDER BY created_at DESC, id DESC LIMIT :limit',
            $parameters,
            $parameterTypes,
        );

        return array_map($this->job(...), $rows);
    }

    public function cancel(string $id, \DateTimeImmutable $at): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }

        // The owner is told, whoever cancelled it.
        return $this->connection->transactional(function () use ($id, $at): bool {
            $cancelled = 1 === $this->connection->executeStatement(
                "UPDATE backoffice_export SET status = 'cancelled', finished_at = ?, claimed_until = NULL WHERE id = ? AND status IN ('pending', 'running')",
                [$at, $id],
                [Types::DATETIMETZ_IMMUTABLE],
            );
            if ($cancelled) {
                $this->notifyOwner($id);
            }

            return $cancelled;
        });
    }

    public function uploadOf(string $id): ?string
    {
        $uploadId = $this->connection->fetchOne('SELECT upload_id FROM backoffice_export WHERE id = ?', [$id]);

        return \is_string($uploadId) ? $uploadId : null;
    }

    public function delete(string $id): void
    {
        $this->connection->executeStatement('DELETE FROM backoffice_transfer_audit WHERE transfer_id = ?', [$id]);
        $this->connection->executeStatement('DELETE FROM backoffice_export WHERE id = ?', [$id]);
    }

    public function audit(TransferAuditEntry $entry): void
    {
        $this->connection->insert('backoffice_transfer_audit', [
            'id' => Uuid::v7()->toRfc4122(),
            'transfer_id' => $entry->transferId,
            'file' => $entry->file,
            'staff_id' => $entry->staffId,
            'staff_name' => $entry->staffName,
            'at' => $entry->at,
            'client_ip' => $entry->clientIp,
        ], ['at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    public function auditOf(string $transferId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT transfer_id, file, staff_id, staff_name, at, client_ip FROM backoffice_transfer_audit WHERE transfer_id = ? ORDER BY at, id',
            [$transferId],
        );

        return array_map(fn (array $row): TransferAuditEntry => new TransferAuditEntry(
            self::text($row['transfer_id']),
            self::text($row['file']),
            self::text($row['staff_id']),
            self::text($row['staff_name']),
            $this->moment($row['at']) ?? throw new \UnexpectedValueException('An audit entry without a moment.'),
            \is_string($row['client_ip']) ? $row['client_ip'] : null,
        ), $rows);
    }

    public function expired(\DateTimeImmutable $at, int $limit): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT id FROM backoffice_export WHERE expires_at <= ? ORDER BY expires_at, id LIMIT ?',
            [$at, $limit],
            [Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function holds(string $jobId, ?string $uploadId): bool
    {
        if (!Uuid::isValid($jobId)) {
            return false;
        }

        // An object is the file of a completed job, or of an active one between its completion in Garage and in the table;
        // the object of a failed or cancelled job is a leftover whose removal by its batch did not happen (R2, R5).
        $held = null === $uploadId
            ? $this->connection->fetchOne("SELECT 1 FROM backoffice_export WHERE id = ? AND status IN ('pending', 'running', 'completed')", [$jobId])
            : $this->connection->fetchOne("SELECT 1 FROM backoffice_export WHERE id = ? AND upload_id = ? AND status IN ('pending', 'running')", [$jobId, $uploadId]);

        return false !== $held;
    }

    /**
     * Step 1 of a batch (E7), in its own short transaction: locks the row, and when the batch is the one the job expects
     * and no other copy holds a live lease, takes the lease with a new token (a pending job becomes running, with the
     * moment of the database as its start). A cancelled job is returned so the batch can clean up after it.
     */
    public function claim(string $id, int $batch, int $leaseSeconds): ?ExportClaim
    {
        return $this->connection->transactional(function () use ($id, $batch, $leaseSeconds): ?ExportClaim {
            $row = $this->connection->fetchAssociative(
                'SELECT type, filters, status, next_batch, cursor, upload_id, parts, rows, size, file_name, started_at, claimed_until > now() AS leased
                 FROM backoffice_export WHERE id = ? FOR UPDATE',
                [$id],
            );
            if (false === $row) {
                return null;
            }
            $status = ExportStatus::from(self::text($row['status']));
            /** @var array<string, mixed> $cursor */
            $cursor = self::json($row['cursor']);
            $uploadId = \is_string($row['upload_id']) ? $row['upload_id'] : null;
            if (ExportStatus::Cancelled === $status) {
                return null === $uploadId && [] === $cursor ? null : ExportClaim::cancelled(self::text($row['type']), $uploadId, $cursor);
            }
            if (!$status->isActive() || self::int($row['next_batch']) !== $batch || true === $row['leased']) {
                return null;
            }

            $token = Uuid::v4()->toRfc4122();
            $startedAt = $this->moment($this->connection->fetchOne(
                "UPDATE backoffice_export SET status = 'running', started_at = coalesce(started_at, now()), claim_token = ?, claimed_until = now() + make_interval(secs => ?)
                 WHERE id = ? RETURNING started_at",
                [$token, $leaseSeconds, $id],
            ));
            \assert(null !== $startedAt);
            /** @var array<string, string> $filters */
            $filters = self::json($row['filters']);
            /** @var array<array-key, string> $parts */
            $parts = self::json($row['parts']);

            return new ExportClaim(
                $token,
                self::text($row['type']),
                $filters,
                [] === $cursor ? null : $cursor,
                $uploadId,
                $parts,
                self::int($row['rows']),
                self::int($row['size']),
                self::text($row['file_name']),
                $startedAt,
            );
        });
    }

    /**
     * Records the upload of the job's file, for the token that holds the lease.
     */
    public function recordUpload(string $id, string $token, string $uploadId): LeaseState
    {
        return $this->conditional('UPDATE backoffice_export SET upload_id = ? WHERE id = ? AND claim_token = ? AND status = \'running\'', [$uploadId, $id, $token], $id, $token);
    }

    /**
     * Extends the lease after a page (E7).
     */
    public function renew(string $id, string $token, int $leaseSeconds): LeaseState
    {
        return $this->conditional(
            "UPDATE backoffice_export SET claimed_until = now() + make_interval(secs => ?) WHERE id = ? AND claim_token = ? AND status = 'running'",
            [$leaseSeconds, $id, $token],
            $id,
            $token,
        );
    }

    /**
     * Step 3 of a batch (E7), in the caller's transaction: the part, the cursor and the counts, and the number of the next
     * batch; the lease is released. A size beyond the room of all files records nothing (StorageFull).
     *
     * @param array<string, mixed>     $cursor
     * @param array<array-key, string> $parts
     */
    public function advance(string $id, string $token, array $cursor, array $parts, int $rows, int $size, int $nextBatch): LeaseState
    {
        $this->lockRoom();

        return $this->conditional(
            "UPDATE backoffice_export SET cursor = ?, parts = ?, rows = ?, size = ?, next_batch = ?, claim_token = NULL, claimed_until = NULL
             WHERE id = ? AND claim_token = ? AND status = 'running' ".self::WITHIN_ROOM,
            [json_encode((object) $cursor, \JSON_THROW_ON_ERROR), json_encode((object) $parts, \JSON_THROW_ON_ERROR), $rows, $size, $nextBatch, $id, $token, $size, $this->storageLimit],
            $id,
            $token,
            limited: true,
        );
    }

    /**
     * The last step of a completed job: the file is complete in the bucket. A size beyond the room of all files records
     * nothing (StorageFull).
     *
     * @param array<array-key, string> $parts
     */
    public function complete(string $id, string $token, array $parts, int $rows, int $size): LeaseState
    {
        return $this->connection->transactional(function () use ($id, $token, $parts, $rows, $size): LeaseState {
            $this->lockRoom();
            $state = $this->conditional(
                "UPDATE backoffice_export SET status = 'completed', finished_at = now(), parts = ?, rows = ?, size = ?, cursor = NULL, upload_id = NULL,
                        claim_token = NULL, claimed_until = NULL
                 WHERE id = ? AND claim_token = ? AND status = 'running' ".self::WITHIN_ROOM,
                [json_encode((object) $parts, \JSON_THROW_ON_ERROR), $rows, $size, $id, $token, $size, $this->storageLimit],
                $id,
                $token,
                limited: true,
            );
            if (LeaseState::Held === $state) {
                $this->notifyOwner($id);
            }

            return $state;
        });
    }

    /**
     * Marks an active job as failed with the Polish message; returns what it still holds, for the clean-up.
     *
     * @return array{type: string, uploadId: ?string, cursor: array<string, mixed>}|null null when the job was not active
     */
    public function fail(string $id, string $message): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->connection->transactional(function () use ($id, $message): ?array {
            $row = $this->connection->fetchAssociative(
                "SELECT type, upload_id, cursor FROM backoffice_export WHERE id = ? AND status IN ('pending', 'running') FOR UPDATE",
                [$id],
            );
            if (false === $row) {
                return null;
            }
            $this->connection->executeStatement(
                "UPDATE backoffice_export SET status = 'failed', finished_at = now(), error = ?, cursor = NULL, upload_id = NULL, claim_token = NULL, claimed_until = NULL
                 WHERE id = ?",
                [$message, $id],
            );
            $this->notifyOwner($id);
            /** @var array<string, mixed> $cursor */
            $cursor = self::json($row['cursor']);

            return ['type' => self::text($row['type']), 'uploadId' => \is_string($row['upload_id']) ? $row['upload_id'] : null, 'cursor' => $cursor];
        });
    }

    /**
     * Gives the lease back after a failed attempt, so the retry of the message can claim the batch at once.
     */
    public function release(string $id, string $token): void
    {
        $this->connection->executeStatement('UPDATE backoffice_export SET claimed_until = NULL WHERE id = ? AND claim_token = ?', [$id, $token]);
    }

    /**
     * Forgets the upload and the cursor of a cancelled job once its batch has aborted the one and closed the other.
     */
    public function cleanedUp(string $id): void
    {
        $this->connection->executeStatement("UPDATE backoffice_export SET upload_id = NULL, cursor = NULL WHERE id = ? AND status = 'cancelled'", [$id]);
    }

    /**
     * The lock of all writes of a size (WITHIN_ROOM), until the end of the caller's transaction; held for one statement.
     */
    private function lockRoom(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of the room of the exports needs the transaction of the write.');
        }
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('backoffice_export:room', 0))");
    }

    /**
     * @param list<mixed> $parameters
     * @param bool        $limited    the statement also checks the room (WITHIN_ROOM): a running job under the token was refused for it
     */
    private function conditional(string $sql, array $parameters, string $id, string $token, bool $limited = false): LeaseState
    {
        if (1 === $this->connection->executeStatement($sql, $parameters)) {
            return LeaseState::Held;
        }
        $row = $this->connection->fetchAssociative('SELECT status, claim_token FROM backoffice_export WHERE id = ?', [$id]);
        if (false === $row || $row['claim_token'] !== $token) {
            return LeaseState::Lost;
        }

        return match ($row['status']) {
            ExportStatus::Cancelled->value => LeaseState::Cancelled,
            ExportStatus::Running->value => $limited ? LeaseState::StorageFull : LeaseState::Lost,
            default => LeaseState::Lost,
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    private function job(array $row): ExportJob
    {
        /** @var array<string, string> $filters */
        $filters = self::json($row['filters']);
        /** @var list<string> $labels */
        $labels = array_values(self::json($row['filter_labels']));

        return new ExportJob(
            self::text($row['id']),
            self::text($row['type']),
            self::text($row['staff_id']),
            self::text($row['staff_name']),
            $filters,
            $labels,
            ExportStatus::from(self::text($row['status'])),
            $this->moment($row['created_at']) ?? throw new \UnexpectedValueException('A job without a creation moment.'),
            $this->moment($row['started_at']),
            $this->moment($row['finished_at']),
            self::int($row['rows']),
            self::int($row['size']),
            \is_string($row['error']) ? $row['error'] : null,
            $this->moment($row['expires_at']) ?? throw new \UnexpectedValueException('A job without an expiry.'),
            self::text($row['file_name']),
        );
    }

    private static function int(mixed $value): int
    {
        \assert(\is_int($value) || (\is_string($value) && is_numeric($value)));

        return (int) $value;
    }

    private static function text(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(mixed $value): array
    {
        if (null === $value) {
            return [];
        }
        $decoded = json_decode(self::text($value), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($decoded));

        return $decoded;
    }

    private function moment(mixed $value): ?\DateTimeImmutable
    {
        $converted = Type::getType(Types::DATETIMETZ_IMMUTABLE)->convertToPHPValue($value, $this->connection->getDatabasePlatform());
        \assert(null === $converted || $converted instanceof \DateTimeImmutable);

        return $converted;
    }

    /**
     * The own notification of the end of a job, by its status and with the name of its file, in the transaction of the
     * change of status (staff-profile spec).
     */
    private function notifyOwner(string $id): void
    {
        /** @var array{status: string, staff_id: string, file_name: string, finished_at: string|null}|false $row */
        $row = $this->connection->fetchAssociative('SELECT status, staff_id, file_name, finished_at FROM backoffice_export WHERE id = ?', [$id]);
        if (false === $row || null === $row['finished_at']) {
            return;
        }
        $this->notifications->notify(StaffNotification::forMember(NotificationType::exportEnded($row['status']), $id, new \DateTimeImmutable($row['finished_at']), $row['staff_id'], $row['file_name']));
    }
}
