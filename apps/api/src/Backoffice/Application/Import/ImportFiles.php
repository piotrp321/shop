<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

/**
 * The files of the import jobs in the private bucket `imports` (R1): the source under the job id, sent by the browser
 * straight to Garage (D7), and the report of errors under the id with `.errors`.
 */
interface ImportFiles
{
    /** Starts the upload of the source (I1). */
    public function createUpload(string $jobId, string $fileName): string;

    /**
     * A presigned PUT of one part with its SHA-256 (I1, S6): Garage refuses a part whose content has another sum.
     *
     * @param string $sha256 base64 of the 32 bytes
     */
    public function partUrl(string $jobId, string $uploadId, int $number, string $sha256): string;

    /**
     * Completes the upload from the parts the browser sent.
     *
     * @param array<int, string> $parts number => ETag
     *
     * @throws ImportUploadIncomplete when Garage refuses the list of parts
     */
    public function complete(string $jobId, string $uploadId, array $parts): void;

    /** The size of the source in bytes. */
    public function size(string $jobId): int;

    /**
     * The bytes of the source from the offset, at most the length, in a temporary stream at its start.
     *
     * @return resource
     */
    public function read(string $jobId, int $offset, int $length);

    /** A presigned GET of the report of errors (I13, S2). */
    public function reportUrl(string $jobId): string;

    /** Removes the source and the report of the job and aborts its upload when one is given; missing ones are no error. */
    public function discard(string $jobId, ?string $uploadId): void;

    /** Sets the CORS rule of the bucket (S3); idempotent. */
    public function setUp(): void;

    /**
     * Aborts the uploads and removes the files started before the moment that belong to no job the predicate keeps (R2).
     *
     * @param \Closure(string $jobId, ?string $uploadId): bool $keep for a file the upload id is null
     *
     * @return int the uploads and files removed
     */
    public function sweep(\Closure $keep, \DateTimeImmutable $before): int;
}
