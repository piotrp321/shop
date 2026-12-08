<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * The files of the export jobs in the private bucket `exports` (R1), named by the job id.
 */
interface ExportFiles
{
    /**
     * A presigned GET of the file, for the browser (E10, S2).
     */
    public function downloadUrl(string $jobId): string;

    /**
     * Removes the file of the job and aborts its upload when one is given; a missing file or upload is not an error.
     */
    public function discard(string $jobId, ?string $uploadId): void;

    /**
     * Sets the CORS rule of the bucket (S3): only the origin of the panel, GET and PUT, the headers of a download and of an
     * upload, the ETag exposed. Idempotent; the setup of the stack and the migration Job of the chart run it.
     */
    public function setUp(): void;

    /**
     * Aborts the uploads and removes the files started before the moment that belong to no job the predicate keeps (R2):
     * the leftovers of a removal or of a job that failed between its upload and its record.
     *
     * @param \Closure(string $jobId, ?string $uploadId): bool $keep for a file the upload id is null
     *
     * @return int the uploads and files removed
     */
    public function sweep(\Closure $keep, \DateTimeImmutable $before): int;
}
