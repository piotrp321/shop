<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * The export jobs and the audit of their downloads. The writes run in the transaction of command.bus.
 */
interface ExportJobs
{
    /**
     * Serialises the creations of the jobs of one staff member until the end of the transaction, so the limit of active
     * jobs (W2) is counted once per creation.
     */
    public function lockStaff(string $staffId): void;

    public function activeCount(string $staffId): int;

    /** The bytes of the files of all jobs (R5). */
    public function storageUsed(): int;

    /**
     * @param array<string, string> $filters
     * @param list<string>          $filterLabels
     */
    public function create(string $id, string $type, string $staffId, string $staffName, array $filters, array $filterLabels, string $fileName, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    public function find(string $id): ?ExportJob;

    /**
     * The jobs from the newest, after the cursor.
     *
     * @param list<string> $types only these types
     *
     * @return list<ExportJob>
     */
    public function page(?string $staffId, array $types, ?string $status, ?ExportListCursor $after, int $limit): array;

    /**
     * Marks a pending or running job as cancelled: its next batch aborts the upload and closes the snapshot (E9).
     *
     * @return bool false when the job is no longer active
     */
    public function cancel(string $id, \DateTimeImmutable $at): bool;

    /**
     * The upload of a job that may still be open, for the removal of its file.
     */
    public function uploadOf(string $id): ?string;

    /** Removes the job and its audit. */
    public function delete(string $id): void;

    public function audit(TransferAuditEntry $entry): void;

    /**
     * @return list<TransferAuditEntry> from the oldest
     */
    public function auditOf(string $transferId): array;

    /**
     * @return list<string> the ids of jobs expired at the moment (R2), at most $limit, the oldest first
     */
    public function expired(\DateTimeImmutable $at, int $limit): array;

    /**
     * Whether the file or upload belongs to a job: a file to any job, an upload to the pending or running job that holds it.
     */
    public function holds(string $jobId, ?string $uploadId): bool;
}
