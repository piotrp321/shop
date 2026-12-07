<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Backoffice\Application\Import\ImportFiles;
use App\Backoffice\Application\Import\ImportUploadIncomplete;
use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\S3\Input\GetObjectRequest;
use AsyncAws\S3\Input\UploadPartRequest;
use AsyncAws\S3\S3Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The files of the imports in the private bucket of Garage (R1, I1, I13): the source under the job's id, sent by the
 * browser part by part to presigned addresses (D7, S6), and the report of errors under the id with `.errors`. Both have
 * their metadata (type, name, no-store) set when they are written (S4). The batches read the source by ranges (F6).
 */
final readonly class GarageImportFiles implements ImportFiles
{
    private const int URL_SECONDS = 60;
    private const string REPORT = '.errors';

    public function __construct(
        #[Autowire(service: 'app.s3_client')]
        private S3Client $s3,
        #[Autowire(service: 'app.s3_public_presigner')]
        private S3Client $presigner,
        #[Autowire('%app.imports_bucket%')]
        private string $bucket,
        #[Autowire('%env(ADMIN_URL)%')]
        private string $adminOrigin,
    ) {
    }

    public function createUpload(string $jobId, string $fileName): string
    {
        $upload = $this->s3->createMultipartUpload([
            'Bucket' => $this->bucket,
            'Key' => $jobId,
            'ContentType' => 'text/csv; charset=utf-8',
            'ContentDisposition' => self::disposition($fileName),
            'CacheControl' => 'no-store',
        ]);

        return $upload->getUploadId() ?? throw new \UnexpectedValueException('Garage started an upload without an id.');
    }

    public function partUrl(string $jobId, string $uploadId, int $number, string $sha256): string
    {
        return $this->presigner->presign(
            new UploadPartRequest([
                'Bucket' => $this->bucket,
                'Key' => $jobId,
                'UploadId' => $uploadId,
                'PartNumber' => $number,
                'ChecksumSHA256' => $sha256,
            ]),
            new \DateTimeImmutable(\sprintf('+%d seconds', self::URL_SECONDS)),
        );
    }

    public function complete(string $jobId, string $uploadId, array $parts): void
    {
        ksort($parts);
        $list = [];
        foreach ($parts as $number => $etag) {
            $list[] = ['PartNumber' => $number, 'ETag' => $etag];
        }
        try {
            $this->s3->completeMultipartUpload([
                'Bucket' => $this->bucket,
                'Key' => $jobId,
                'UploadId' => $uploadId,
                'MultipartUpload' => ['Parts' => $list],
            ])->resolve();
        } catch (ClientException $exception) {
            // A missing part, a wrong ETag or a part below the minimum size: the browser sends the file again.
            throw new ImportUploadIncomplete(previous: $exception);
        }
    }

    public function size(string $jobId): int
    {
        return $this->s3->headObject(['Bucket' => $this->bucket, 'Key' => $jobId])->getContentLength()
            ?? throw new \UnexpectedValueException('Garage returned an object without a length.');
    }

    public function read(string $jobId, int $offset, int $length)
    {
        \assert($offset >= 0 && $length > 0);
        $object = $this->s3->getObject([
            'Bucket' => $this->bucket,
            'Key' => $jobId,
            'Range' => \sprintf('bytes=%d-%d', $offset, $offset + $length - 1),
        ]);
        $range = fopen('php://temp', 'w+');
        \assert(false !== $range);
        foreach ($object->getBody()->getChunks() as $chunk) {
            fwrite($range, $chunk);
        }
        rewind($range);

        return $range;
    }

    /**
     * Writes the report of errors (I13) in place of the previous one.
     *
     * @param resource $body
     */
    public function writeReport(string $jobId, string $fileName, $body): void
    {
        $this->s3->putObject([
            'Bucket' => $this->bucket,
            'Key' => $jobId.self::REPORT,
            'Body' => $body,
            'ContentType' => 'text/csv; charset=utf-8',
            'ContentDisposition' => self::disposition($fileName),
            'CacheControl' => 'no-store',
        ])->resolve();
    }

    public function reportUrl(string $jobId): string
    {
        return $this->presigner->presign(
            new GetObjectRequest(['Bucket' => $this->bucket, 'Key' => $jobId.self::REPORT]),
            new \DateTimeImmutable(\sprintf('+%d seconds', self::URL_SECONDS)),
        );
    }

    public function discard(string $jobId, ?string $uploadId): void
    {
        if (null !== $uploadId) {
            $this->abortQuietly($jobId, $uploadId);
        }
        // Deleting a missing object succeeds in S3.
        $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $jobId])->resolve();
        $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $jobId.self::REPORT])->resolve();
    }

    public function setUp(): void
    {
        $this->s3->putBucketCors([
            'Bucket' => $this->bucket,
            'CORSConfiguration' => ['CORSRules' => [[
                'AllowedOrigins' => [rtrim($this->adminOrigin, '/')],
                'AllowedMethods' => ['GET', 'PUT'],
                'AllowedHeaders' => ['content-type', 'x-amz-checksum-sha256', 'range'],
                'ExposeHeaders' => ['ETag'],
            ]]],
        ])->resolve();
    }

    public function sweep(\Closure $keep, \DateTimeImmutable $before): int
    {
        $removed = 0;
        foreach ($this->s3->listMultipartUploads(['Bucket' => $this->bucket])->getUploads() as $upload) {
            $key = $upload->getKey();
            $uploadId = $upload->getUploadId();
            $initiated = $upload->getInitiated();
            if (null === $key || null === $uploadId || null === $initiated || $initiated >= $before || $keep($key, $uploadId)) {
                continue;
            }
            $this->abortQuietly($key, $uploadId);
            ++$removed;
        }
        foreach ($this->s3->listObjectsV2(['Bucket' => $this->bucket])->getContents() as $object) {
            $key = $object->getKey();
            $modified = $object->getLastModified();
            if (null === $key || null === $modified || $modified >= $before || $keep(self::jobOf($key), null)) {
                continue;
            }
            $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $key])->resolve();
            ++$removed;
        }

        return $removed;
    }

    private static function jobOf(string $key): string
    {
        return str_ends_with($key, self::REPORT) ? substr($key, 0, -\strlen(self::REPORT)) : $key;
    }

    private static function disposition(string $fileName): string
    {
        // The name is the staff member's: only its safe characters go into the header, the full one as RFC 5987.
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fileName) ?? 'import.csv';

        return \sprintf("attachment; filename=\"%s\"; filename*=UTF-8''%s", $ascii, rawurlencode($fileName));
    }

    /**
     * An upload that is already gone (completed, aborted by another copy) is not an error of the clean-up.
     */
    private function abortQuietly(string $key, string $uploadId): void
    {
        try {
            $this->s3->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId])->resolve();
        } catch (ClientException $exception) {
            if (404 !== $exception->getResponse()->getStatusCode()) {
                throw $exception;
            }
        }
    }
}
