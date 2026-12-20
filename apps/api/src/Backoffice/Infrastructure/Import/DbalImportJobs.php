<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Backoffice\Application\Export\ExportListCursor;
use App\Backoffice\Application\Import\ImportJob;
use App\Backoffice\Application\Import\ImportJobs;
use App\Backoffice\Application\Import\ImportPhase;
use App\Backoffice\Application\Import\ImportStatus;
use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Notification\StaffNotification;
use App\Backoffice\Application\Notification\StaffNotifications;
use App\Backoffice\Infrastructure\Export\LeaseState;
use App\Shared\Application\Audit\AuditActor;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * backoffice_import, backoffice_import_key and backoffice_import_error through DBAL (the records only define the
 * schema). Besides the port of the application it holds the steps of a batch (I11): the claim under a lock of the row
 * in a short transaction with a lease, conditional writes on the lease token, the lock of the job for one unit of the
 * execution, and the keys of the file inserted with `ON CONFLICT` (I12).
 */
final readonly class DbalImportJobs implements ImportJobs
{
    private const string COLUMNS = 'id, type, staff_id, staff_name, file_name, size, status, phase, created_at, finished_at, error, data_offset, byte_offset,
        rows, invalid_rows, created, changed, unchanged, applied_rows, failed_rows, has_report, approved_by_name, approved_at, expires_at';

    /** A reason for a cell that has one already is added to it; the same reason again (a retried batch) changes nothing. */
    private const string ADD_REASON = "ON CONFLICT (import_id, row, column_name) DO UPDATE SET reason = backoffice_import_error.reason || ' ' || EXCLUDED.reason
             WHERE strpos(backoffice_import_error.reason, EXCLUDED.reason) = 0";

    public function __construct(private Connection $connection, private StaffNotifications $notifications, private AuditTrail $audit)
    {
    }

    public function lockStaff(string $staffId): void
    {
        // Outside a transaction the lock would end with its own statement and guard nothing.
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of the staff member\'s imports needs the transaction of the creation.');
        }
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('backoffice_import:' || ?, 0))", [$staffId]);
    }

    public function activeCount(string $staffId): int
    {
        return self::int($this->connection->fetchOne(
            "SELECT count(*) FROM backoffice_import WHERE staff_id = ? AND status IN ('pending', 'validating', 'running')",
            [$staffId],
        ));
    }

    public function create(string $id, string $type, string $staffId, string $staffName, string $fileName, int $size, string $uploadId, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->insert('backoffice_import', [
            'id' => $id,
            'type' => $type,
            'staff_id' => $staffId,
            'staff_name' => $staffName,
            'file_name' => $fileName,
            'size' => $size,
            'status' => ImportStatus::Pending->value,
            'upload_id' => $uploadId,
            'created_at' => $createdAt,
            'expires_at' => $expiresAt,
        ], ['created_at' => Types::DATETIMETZ_IMMUTABLE, 'expires_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    public function find(string $id): ?ImportJob
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM backoffice_import WHERE id = ?', [$id]);

        return false === $row ? null : $this->job($row);
    }

    public function lockPending(string $id): ?string
    {
        $uploadId = $this->connection->fetchOne("SELECT upload_id FROM backoffice_import WHERE id = ? AND status = 'pending' AND upload_id IS NOT NULL FOR UPDATE", [$id]);

        return \is_string($uploadId) ? $uploadId : null;
    }

    public function startValidation(string $id, array $header, int $dataOffset): void
    {
        $this->connection->executeStatement(
            "UPDATE backoffice_import SET status = 'validating', phase = 'validation', header = ?, data_offset = ?, byte_offset = ?, row_number = 1, next_batch = 0, upload_id = NULL
             WHERE id = ? AND status = 'pending'",
            [json_encode((object) $header, \JSON_THROW_ON_ERROR), $dataOffset, $dataOffset, $id],
        );
    }

    public function refuse(string $id, string $reason): void
    {
        $this->connection->transactional(function () use ($id, $reason): void {
            $refused = 1 === $this->connection->executeStatement(
                "UPDATE backoffice_import SET status = 'failed', error = ?, finished_at = now(), upload_id = NULL WHERE id = ? AND status = 'pending'",
                [$reason, $id],
            );
            if ($refused) {
                $this->notifyOwner($id, 'finished_at');
            }
        });
    }

    public function approve(string $id, string $staffId, string $staffName, \DateTimeImmutable $at): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }

        return 1 === $this->connection->executeStatement(
            "UPDATE backoffice_import SET status = 'running', phase = 'execution', byte_offset = data_offset, row_number = 1, next_batch = 0,
                    created = 0, changed = 0, unchanged = 0, approved_by_id = ?, approved_by_name = ?, approved_at = ?
             WHERE id = ? AND status = 'awaiting_approval'",
            [$staffId, $staffName, $at, $id],
            [2 => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function cancel(string $id, \DateTimeImmutable $at): ?ImportStatus
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->connection->transactional(function () use ($id, $at): ?ImportStatus {
            $status = $this->connection->fetchOne('SELECT status FROM backoffice_import WHERE id = ? FOR UPDATE', [$id]);
            if (!\is_string($status) || !($previous = ImportStatus::from($status))->isCancellable()) {
                return null;
            }
            $this->connection->executeStatement(
                "UPDATE backoffice_import SET status = 'cancelled', finished_at = ?, upload_id = NULL, claimed_until = NULL WHERE id = ?",
                [$at, $id],
                [Types::DATETIMETZ_IMMUTABLE],
            );
            // The owner is told, whoever cancelled it.
            $this->notifyOwner($id, 'finished_at');

            return $previous;
        });
    }

    public function clearWork(string $id): void
    {
        $this->connection->executeStatement('DELETE FROM backoffice_import_key WHERE import_id = ?', [$id]);
        $this->connection->executeStatement('DELETE FROM backoffice_import_error WHERE import_id = ?', [$id]);
    }

    public function uploadOf(string $id): ?string
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $uploadId = $this->connection->fetchOne('SELECT upload_id FROM backoffice_import WHERE id = ?', [$id]);

        return \is_string($uploadId) ? $uploadId : null;
    }

    public function lockStatus(string $id): ?ImportStatus
    {
        $status = $this->connection->fetchOne('SELECT status FROM backoffice_import WHERE id = ? FOR UPDATE', [$id]);

        return \is_string($status) ? ImportStatus::from($status) : null;
    }

    public function delete(string $id): void
    {
        $this->clearWork($id);
        $this->connection->executeStatement('DELETE FROM backoffice_transfer_audit WHERE transfer_id = ?', [$id]);
        $this->connection->executeStatement('DELETE FROM backoffice_import WHERE id = ?', [$id]);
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
            'SELECT '.self::COLUMNS.' FROM backoffice_import WHERE '.implode(' AND ', $where).' ORDER BY created_at DESC, id DESC LIMIT :limit',
            $parameters,
            $parameterTypes,
        );

        return array_map($this->job(...), $rows);
    }

    public function expired(\DateTimeImmutable $at, int $limit): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT id FROM backoffice_import WHERE expires_at <= ? ORDER BY expires_at, id LIMIT ?',
            [$at, $limit],
            [Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function abandon(\DateTimeImmutable $pendingBefore, \DateTimeImmutable $awaitingBefore, int $limit): array
    {
        // A job given up on is cancelled too: its owner is told, in the same transaction.
        $rows = $this->connection->transactional(function () use ($pendingBefore, $awaitingBefore, $limit): array {
            $rows = $this->connection->fetchAllAssociative(
                "WITH picked AS (
                 SELECT id, upload_id FROM backoffice_import
                 WHERE (status = 'pending' AND created_at < :pending) OR (status = 'awaiting_approval' AND validated_at < :awaiting)
                 ORDER BY created_at, id LIMIT :limit FOR UPDATE SKIP LOCKED
             )
             UPDATE backoffice_import job SET status = 'cancelled', finished_at = now(), upload_id = NULL, claimed_until = NULL
             FROM picked WHERE job.id = picked.id
             RETURNING job.id, picked.upload_id",
                ['pending' => $pendingBefore, 'awaiting' => $awaitingBefore, 'limit' => $limit],
                ['pending' => Types::DATETIMETZ_IMMUTABLE, 'awaiting' => Types::DATETIMETZ_IMMUTABLE],
            );
            foreach ($rows as $row) {
                $this->notifyOwner(self::text($row['id']), 'finished_at');
            }

            return $rows;
        });

        return array_map(static fn (array $row): array => [
            'id' => self::text($row['id']),
            'uploadId' => \is_string($row['upload_id']) ? $row['upload_id'] : null,
        ], $rows);
    }

    public function holds(string $jobId, ?string $uploadId): bool
    {
        if (!Uuid::isValid($jobId)) {
            return false;
        }

        $held = null === $uploadId
            ? $this->connection->fetchOne('SELECT 1 FROM backoffice_import WHERE id = ?', [$jobId])
            : $this->connection->fetchOne("SELECT 1 FROM backoffice_import WHERE id = ? AND upload_id = ? AND status = 'pending'", [$jobId, $uploadId]);

        return false !== $held;
    }

    /**
     * The first step of a batch (I11), in its own short transaction: locks the row, and when the batch is the one the
     * job expects in its phase and no other copy holds a live lease, takes the lease with a new token. A cancelled job
     * is returned so the batch can clean up after it.
     */
    public function claim(string $id, ImportPhase $phase, int $batch, int $leaseSeconds): ?ImportClaim
    {
        return $this->connection->transactional(function () use ($id, $phase, $batch, $leaseSeconds): ?ImportClaim {
            $row = $this->connection->fetchAssociative(
                'SELECT type, status, phase, next_batch, header, size, byte_offset, row_number, rows, staff_id, staff_name, claimed_until > now() AS leased
                 FROM backoffice_import WHERE id = ? FOR UPDATE',
                [$id],
            );
            if (false === $row) {
                return null;
            }
            $status = ImportStatus::from(self::text($row['status']));
            if (ImportStatus::Cancelled === $status) {
                return ImportClaim::cancelled(self::text($row['type']));
            }
            $expected = ImportPhase::Validation === $phase ? ImportStatus::Validating : ImportStatus::Running;
            if ($expected !== $status || $phase->value !== $row['phase'] || self::int($row['next_batch']) !== $batch || true === $row['leased']) {
                return null;
            }

            $token = Uuid::v4()->toRfc4122();
            $this->connection->executeStatement(
                'UPDATE backoffice_import SET claim_token = ?, claimed_until = now() + make_interval(secs => ?) WHERE id = ?',
                [$token, $leaseSeconds, $id],
            );

            return new ImportClaim(
                false,
                $token,
                self::text($row['type']),
                self::json($row['header']),
                self::int($row['size']),
                self::int($row['byte_offset']),
                self::int($row['row_number']),
                self::int($row['rows']),
                self::text($row['staff_id']),
                self::text($row['staff_name']),
            );
        });
    }

    /**
     * Gives the lease back after a failed attempt or before a delayed batch, so the next copy can claim it at once.
     */
    public function release(string $id, string $token): void
    {
        $this->connection->executeStatement('UPDATE backoffice_import SET claimed_until = NULL WHERE id = ? AND claim_token = ?', [$id, $token]);
    }

    /**
     * Records the keys of a unit of the validation (I12) in one statement and returns those another unit already
     * holds, with the row that holds them first; the first holder learns of the repetition at the end of the
     * validation. The keys travel as one JSON parameter; they are distinct, so the upsert touches each row once.
     *
     * @param list<ImportKey> $keys distinct keys of one unit
     *
     * @return array<string, int> key => the row of its first holder
     */
    public function recordKeys(string $id, array $keys, int $firstRow, int $rows, ?ImportOutcome $outcome): array
    {
        if ([] === $keys) {
            return [];
        }
        $held = $this->connection->fetchAllAssociative(
            'INSERT INTO backoffice_import_key AS held (import_id, key, column_name, value, row, first_row, rows, outcome)
             SELECT CAST(:id AS uuid), k.key, k.column_name, k.value, k.row, CAST(:first_row AS bigint), CAST(:rows AS int), CAST(:outcome AS varchar)
             FROM jsonb_to_recordset(CAST(:keys AS jsonb)) AS k(key text, column_name varchar, value text, row bigint)
             ON CONFLICT (import_id, key) DO UPDATE SET duplicate_row = coalesce(held.duplicate_row, EXCLUDED.row)
             RETURNING held.key, (xmax = 0) AS inserted, held.row',
            [
                'id' => $id,
                'first_row' => $firstRow,
                'rows' => $rows,
                'outcome' => $outcome?->value,
                'keys' => json_encode(array_map(static fn (ImportKey $key): array => ['key' => $key->key, 'column_name' => $key->column, 'value' => $key->value, 'row' => $key->row], $keys), \JSON_THROW_ON_ERROR),
            ],
        );
        $taken = [];
        foreach ($held as $row) {
            if (true !== $row['inserted']) {
                $taken[self::text($row['key'])] = self::int($row['row']);
            }
        }

        return $taken;
    }

    /**
     * The unit whose keys were recorded as valid turned out invalid: its keys no longer count it with an outcome.
     *
     * @param list<ImportKey> $keys
     */
    public function invalidateKeys(string $id, array $keys, int $firstRow): void
    {
        if ([] === $keys) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE backoffice_import_key SET outcome = NULL WHERE import_id = :id AND first_row = :row AND key IN (:keys)',
            ['id' => $id, 'row' => $firstRow, 'keys' => array_map(static fn (ImportKey $key): string => $key->key, $keys)],
            ['keys' => ArrayParameterType::STRING],
        );
    }

    /**
     * The keys of a unit of the execution that the file holds more than once (I12), with their errors.
     *
     * @param list<ImportKey> $keys
     *
     * @return list<ImportRowError>
     */
    public function repeated(string $id, array $keys): array
    {
        if ([] === $keys) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT key, row, duplicate_row FROM backoffice_import_key WHERE import_id = :id AND key IN (:keys) AND duplicate_row IS NOT NULL',
            ['id' => $id, 'keys' => array_map(static fn (ImportKey $key): string => $key->key, $keys)],
            ['keys' => ArrayParameterType::STRING],
        );
        $held = [];
        foreach ($rows as $row) {
            $held[self::text($row['key'])] = [self::int($row['row']), self::int($row['duplicate_row'])];
        }
        $errors = [];
        foreach ($keys as $key) {
            if (!isset($held[$key->key])) {
                continue;
            }
            [$first, $second] = $held[$key->key];
            $errors[] = new ImportRowError($key->row, $key->column, self::repetition($key->value, $key->column, $key->row === $first ? $second : $first));
        }

        return $errors;
    }

    /**
     * A cell has one line of the report: a second reason of the same row and column is added to it, once.
     *
     * @param list<ImportRowError> $errors
     */
    public function recordErrors(string $id, array $errors): void
    {
        $cells = [];
        foreach ($errors as $error) {
            $cell = $error->row.';'.$error->column;
            $reason = $cells[$cell][2] ?? null;
            $cells[$cell] = [$error->row, $error->column, null === $reason || str_contains($reason, $error->reason) ? ($reason ?? $error->reason) : $reason.' '.$error->reason];
        }
        foreach (array_chunk(array_values($cells), 500) as $chunk) {
            $values = [];
            $parameters = [];
            foreach ($chunk as [$row, $column, $reason]) {
                $values[] = '(?, ?, ?, ?)';
                array_push($parameters, $id, $row, $column, $reason);
            }
            $this->connection->executeStatement(
                'INSERT INTO backoffice_import_error (import_id, row, column_name, reason) VALUES '.implode(', ', $values).'
                 '.self::ADD_REASON,
                $parameters,
            );
        }
    }

    /**
     * The end of a batch of the validation, in the caller's transaction: its counts, its position and the number of
     * the next batch; the lease is released.
     */
    public function advanceValidation(string $id, string $token, ImportProgress $progress, int $nextBatch): LeaseState
    {
        return $this->conditional(
            "UPDATE backoffice_import SET byte_offset = ?, row_number = ?, rows = rows + ?, invalid_rows = invalid_rows + ?, created = created + ?,
                    changed = changed + ?, unchanged = unchanged + ?, next_batch = ?, claim_token = NULL, claimed_until = NULL
             WHERE id = ? AND claim_token = ? AND status = 'validating'",
            [$progress->byteOffset, $progress->rowNumber, $progress->rows, $progress->invalidRows, $progress->created, $progress->changed, $progress->unchanged, $nextBatch, $id, $token],
            $id,
            $token,
        );
    }

    /**
     * After the last record of the validation, in the transaction of its batch (so once): the first holder of a key
     * another unit repeats is an error too (I12), and its unit leaves the counts of what it would do.
     */
    public function reportRepetitions(string $id): void
    {
        $this->connection->executeStatement(
            "INSERT INTO backoffice_import_error (import_id, row, column_name, reason)
             SELECT import_id, row, column_name, format('Wartość %s w kolumnie %s powtarza się w wierszu %s.', value, column_name, duplicate_row)
             FROM backoffice_import_key WHERE import_id = ? AND duplicate_row IS NOT NULL
             ".self::ADD_REASON,
            [$id],
        );
        $this->connection->executeStatement(
            "WITH units AS (
                 SELECT DISTINCT first_row, rows, outcome FROM backoffice_import_key
                 WHERE import_id = :id AND outcome IS NOT NULL AND first_row IN (
                     SELECT first_row FROM backoffice_import_key WHERE import_id = :id AND duplicate_row IS NOT NULL
                 )
             ), counts AS (
                 SELECT coalesce(sum(rows), 0) AS rows, count(*) FILTER (WHERE outcome = 'created') AS created,
                        count(*) FILTER (WHERE outcome = 'changed') AS changed, count(*) FILTER (WHERE outcome = 'unchanged') AS unchanged
                 FROM units
             )
             UPDATE backoffice_import AS job SET invalid_rows = job.invalid_rows + counts.rows, created = job.created - counts.created,
                    changed = job.changed - counts.changed, unchanged = job.unchanged - counts.unchanged
             FROM counts WHERE job.id = :id",
            ['id' => $id],
        );
    }

    /**
     * Locks the job for the writes at the end of a batch: the lease is still this batch's.
     */
    public function lockBatch(string $id, string $token, ImportStatus $status): LeaseState
    {
        $row = $this->connection->fetchAssociative('SELECT status, claim_token FROM backoffice_import WHERE id = ? FOR UPDATE', [$id]);
        if (false === $row) {
            return LeaseState::Lost;
        }
        if (ImportStatus::Cancelled->value === $row['status']) {
            return LeaseState::Cancelled;
        }

        return $status->value === $row['status'] && $token === $row['claim_token'] ? LeaseState::Held : LeaseState::Lost;
    }

    /**
     * Locks the job for one unit of the execution (I11): the lease is still this batch's and the job stands at the row
     * the unit follows, so a stale copy or a retry never applies a unit twice.
     */
    public function lockUnit(string $id, string $token, int $rowNumber): LeaseState
    {
        $row = $this->connection->fetchAssociative('SELECT status, claim_token, row_number FROM backoffice_import WHERE id = ? FOR UPDATE', [$id]);
        if (false === $row) {
            return LeaseState::Lost;
        }
        if (ImportStatus::Cancelled->value === $row['status']) {
            return LeaseState::Cancelled;
        }

        return ImportStatus::Running->value === $row['status'] && $token === $row['claim_token'] && $rowNumber === self::int($row['row_number'])
            ? LeaseState::Held
            : LeaseState::Lost;
    }

    /**
     * The position after a unit of the execution and its counts, under the lock of lockUnit(); the lease is extended. The
     * outcome of an applied unit counts it as created, changed or unchanged: the approval set these counts to 0, so after
     * the execution they say what the writes did, not what the validation expected.
     */
    public function advanceUnit(string $id, int $byteOffset, int $rowNumber, int $appliedRows, int $failedRows, int $leaseSeconds, ?ImportOutcome $outcome = null): void
    {
        $this->connection->executeStatement(
            'UPDATE backoffice_import SET byte_offset = ?, row_number = ?, applied_rows = applied_rows + ?, failed_rows = failed_rows + ?,
                    created = created + ?, changed = changed + ?, unchanged = unchanged + ?, claimed_until = now() + make_interval(secs => ?)
             WHERE id = ?',
            [
                $byteOffset, $rowNumber, $appliedRows, $failedRows,
                (int) (ImportOutcome::Created === $outcome), (int) (ImportOutcome::Changed === $outcome), (int) (ImportOutcome::Unchanged === $outcome),
                $leaseSeconds, $id,
            ],
        );
    }

    /**
     * The end of a batch of the execution, in the caller's transaction: the position after the records it skipped (blank
     * lines) and the number of the next batch; the lease is released.
     */
    public function advanceExecution(string $id, string $token, int $byteOffset, int $rowNumber, int $nextBatch): LeaseState
    {
        return $this->conditional(
            "UPDATE backoffice_import SET byte_offset = greatest(byte_offset, ?), row_number = greatest(row_number, ?), next_batch = ?, claim_token = NULL, claimed_until = NULL
             WHERE id = ? AND claim_token = ? AND status = 'running'",
            [$byteOffset, $rowNumber, $nextBatch, $id, $token],
            $id,
            $token,
        );
    }

    /**
     * The errors of the job in the order of the rows (I13), page by page.
     *
     * @return \Generator<int, ImportRowError>
     */
    public function errors(string $id): \Generator
    {
        $after = [0, ''];
        do {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT row, column_name, reason FROM backoffice_import_error WHERE import_id = ? AND (row, column_name) > (?, ?) ORDER BY row, column_name LIMIT 1000',
                [$id, $after[0], $after[1]],
            );
            foreach ($rows as $row) {
                $after = [self::int($row['row']), self::text($row['column_name'])];
                yield new ImportRowError($after[0], $after[1], self::text($row['reason']));
            }
        } while (1000 === \count($rows));
    }

    public function hasErrors(string $id): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM backoffice_import_error WHERE import_id = ? LIMIT 1', [$id]);
    }

    /**
     * The end of the validation (I3): the job waits for the approval, its report of errors written; the errors are
     * gone, the keys stay for the execution.
     */
    public function finishValidation(string $id, string $token, bool $hasReport): LeaseState
    {
        return $this->connection->transactional(function () use ($id, $token, $hasReport): LeaseState {
            $state = $this->conditional(
                "UPDATE backoffice_import SET status = 'awaiting_approval', phase = NULL, validated_at = now(), has_report = ?, next_batch = 0,
                        claim_token = NULL, claimed_until = NULL
                 WHERE id = ? AND claim_token = ? AND status = 'validating'",
                [$hasReport, $id, $token],
                $id,
                $token,
                [Types::BOOLEAN],
            );
            if (LeaseState::Held === $state) {
                $this->connection->executeStatement('DELETE FROM backoffice_import_error WHERE import_id = ?', [$id]);
                $this->notifyOwner($id, 'validated_at');
            }

            return $state;
        });
    }

    /**
     * The end of the execution (I4): completed, with errors when a row failed; the working tables are gone.
     */
    public function finishExecution(string $id, string $token, bool $hasReport): LeaseState
    {
        return $this->connection->transactional(function () use ($id, $token, $hasReport): LeaseState {
            $state = $this->conditional(
                "UPDATE backoffice_import SET status = CASE WHEN failed_rows > 0 OR ? THEN 'completed_with_errors' ELSE 'completed' END,
                        phase = NULL, finished_at = now(), has_report = ?, claim_token = NULL, claimed_until = NULL
                 WHERE id = ? AND claim_token = ? AND status = 'running'",
                [$hasReport, $hasReport, $id, $token],
                $id,
                $token,
                [Types::BOOLEAN, Types::BOOLEAN],
            );
            if (LeaseState::Held === $state) {
                $this->clearWork($id);
                $this->notifyOwner($id, 'finished_at');
                $this->auditCompletion($id);
            }

            return $state;
        });
    }

    /**
     * The entry of the end of an approved import (docs/features/audit-log/spec.md, "Zapis (D2)"): in the transaction
     * that ends it, with the staff member who approved it as the actor and the counts of the rows as the summary.
     */
    private function auditCompletion(string $id): void
    {
        /** @var array{type: string, file_name: string, status: string, approved_by_id: string|null, approved_by_name: string|null, created: int, changed: int, unchanged: int, applied_rows: int, failed_rows: int}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT type, file_name, status, approved_by_id, approved_by_name, created, changed, unchanged, applied_rows, failed_rows FROM backoffice_import WHERE id = ?',
            [$id],
        );
        if (false === $row) {
            return;
        }
        $change = AuditChange::action(TransferAudit::import(), $id, $row['file_name'], TransferAudit::COMPLETED, null, ['type' => $row['type'], 'status' => $row['status']])
            ->withSummary(TransferAudit::importCounts($row['created'], $row['changed'], $row['unchanged'], $row['applied_rows'], $row['failed_rows']));
        if (null !== $row['approved_by_id']) {
            $change = $change->by(AuditActor::staff($row['approved_by_id'], $row['approved_by_name'] ?? $row['approved_by_id']));
        }
        $this->audit->record($change);
    }

    /**
     * Marks a job in a phase as failed with the Polish message; its working tables are gone.
     *
     * @return bool false when the job was in no phase
     */
    public function fail(string $id, string $message): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }

        return $this->connection->transactional(function () use ($id, $message): bool {
            $failed = 1 === $this->connection->executeStatement(
                "UPDATE backoffice_import SET status = 'failed', phase = NULL, finished_at = now(), error = ?, claim_token = NULL, claimed_until = NULL
                 WHERE id = ? AND status IN ('validating', 'running')",
                [$message, $id],
            );
            if ($failed) {
                $this->clearWork($id);
                $this->notifyOwner($id, 'finished_at');
            }

            return $failed;
        });
    }

    public static function repetition(string $value, string $column, int $otherRow): string
    {
        return \sprintf('Wartość %s w kolumnie %s powtarza się w wierszu %d.', $value, $column, $otherRow);
    }

    /**
     * @param list<mixed>                     $parameters
     * @param array<int<0, max>, string|Type> $types
     */
    private function conditional(string $sql, array $parameters, string $id, string $token, array $types = []): LeaseState
    {
        if (1 === $this->connection->executeStatement($sql, $parameters, $types)) {
            return LeaseState::Held;
        }
        $row = $this->connection->fetchAssociative('SELECT status, claim_token FROM backoffice_import WHERE id = ?', [$id]);

        return false !== $row && $row['claim_token'] === $token && ImportStatus::Cancelled->value === $row['status'] ? LeaseState::Cancelled : LeaseState::Lost;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function job(array $row): ImportJob
    {
        $status = ImportStatus::from(self::text($row['status']));

        return new ImportJob(
            self::text($row['id']),
            self::text($row['type']),
            self::text($row['staff_id']),
            self::text($row['staff_name']),
            self::text($row['file_name']),
            self::int($row['size']),
            $status,
            $this->moment($row['created_at']) ?? throw new \UnexpectedValueException('A job without a creation moment.'),
            $this->moment($row['finished_at']),
            \is_string($row['error']) ? $row['error'] : null,
            self::progress($status, \is_string($row['phase']) ? $row['phase'] : null, self::int($row['data_offset']), self::int($row['byte_offset']), self::int($row['size'])),
            self::int($row['rows']),
            self::int($row['invalid_rows']),
            self::int($row['created']),
            self::int($row['changed']),
            self::int($row['unchanged']),
            self::int($row['applied_rows']),
            self::int($row['failed_rows']),
            true === $row['has_report'],
            \is_string($row['approved_by_name']) ? $row['approved_by_name'] : null,
            $this->moment($row['approved_at']),
            $this->moment($row['expires_at']) ?? throw new \UnexpectedValueException('A job without an expiry.'),
        );
    }

    /**
     * The percent of the records of the current phase already read; a job past both phases is at 100.
     */
    private static function progress(ImportStatus $status, ?string $phase, int $dataOffset, int $byteOffset, int $size): int
    {
        if (null === $phase) {
            return \in_array($status, [ImportStatus::Pending, ImportStatus::Failed, ImportStatus::Cancelled], true) ? 0 : 100;
        }
        $records = $size - $dataOffset;

        return $records <= 0 ? 100 : max(0, min(100, intdiv(100 * ($byteOffset - $dataOffset), $records)));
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
     * The own notification of the end of a phase, in the transaction of the change of status (staff-profile spec):
     * validated_at is the wait for the approval, finished_at the end by the status; the label is the name of the file.
     */
    private function notifyOwner(string $id, string $atColumn): void
    {
        /** @var array{status: string, staff_id: string, file_name: string, at: string|null}|false $row */
        $row = $this->connection->fetchAssociative('SELECT status, staff_id, file_name, '.$atColumn.' AS at FROM backoffice_import WHERE id = ?', [$id]);
        if (false === $row || null === $row['at']) {
            return;
        }
        $type = 'validated_at' === $atColumn ? NotificationType::ImportAwaitingApproval : NotificationType::importEnded($row['status']);
        $this->notifications->notify(StaffNotification::forMember($type, $id, new \DateTimeImmutable($row['at']), $row['staff_id'], $row['file_name']));
    }
}
