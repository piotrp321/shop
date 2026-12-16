<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Export\ExportListCursor;

/**
 * The import jobs (I2) and their working tables (I12, I13). The writes run in the transaction of command.bus; the steps
 * of a batch are the adapter's own.
 */
interface ImportJobs
{
    /**
     * Serialises the creations of the jobs of one staff member until the end of the transaction, so the limit of active
     * jobs (W2) is counted once per creation.
     */
    public function lockStaff(string $staffId): void;

    public function activeCount(string $staffId): int;

    public function create(string $id, string $type, string $staffId, string $staffName, string $fileName, int $size, string $uploadId, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    public function find(string $id): ?ImportJob;

    /**
     * Locks the row of a pending job until the end of the transaction, so the upload is completed once.
     *
     * @return string|null its upload, null when the job is not pending
     */
    public function lockPending(string $id): ?string;

    /**
     * The validation starts: the header as read, the first byte of the records.
     *
     * @param array<string, mixed> $header
     */
    public function startValidation(string $id, array $header, int $dataOffset): void;

    /** A pending job whose file was refused: the upload is gone, the job failed with the Polish reason. */
    public function refuse(string $id, string $reason): void;

    /**
     * The execution starts from the first record again (I4).
     *
     * @return bool false when the job is not awaiting the approval
     */
    public function approve(string $id, string $staffId, string $staffName, \DateTimeImmutable $at): bool;

    /**
     * Marks a job as cancelled (I15): a running batch stops before its next unit and cleans up.
     *
     * @return ImportStatus|null the status it had, null when it could not be cancelled
     */
    public function cancel(string $id, \DateTimeImmutable $at): ?ImportStatus;

    /** Removes the working tables of a job (I12, I13). */
    public function clearWork(string $id): void;

    /** The upload of a job that may still be open, for the removal of its file. */
    public function uploadOf(string $id): ?string;

    /** The status of a job read under the lock of its row, null for an unknown job. */
    public function lockStatus(string $id): ?ImportStatus;

    /** Removes the job, its working tables and its audit. */
    public function delete(string $id): void;

    /**
     * The jobs from the newest, after the cursor.
     *
     * @param list<string> $types only these types
     *
     * @return list<ImportJob>
     */
    public function page(?string $staffId, array $types, ?string $status, ?ExportListCursor $after, int $limit): array;

    /**
     * @return list<string> the ids of jobs expired at the moment (R2), at most $limit, the oldest first
     */
    public function expired(\DateTimeImmutable $at, int $limit): array;

    /**
     * Cancels the pending jobs created before the first moment and the jobs awaiting the approval since before the
     * second (I1, I4).
     *
     * @return list<array{id: string, uploadId: ?string}> the cancelled jobs, for the abort of their uploads
     */
    public function abandon(\DateTimeImmutable $pendingBefore, \DateTimeImmutable $awaitingBefore, int $limit): array;

    /**
     * Whether the file or upload belongs to a job: a file (the source or its report) to any job, an upload to the
     * pending job that holds it.
     */
    public function holds(string $jobId, ?string $uploadId): bool;
}
