<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

use App\Backoffice\Application\Export\ExportFiles;
use AsyncAws\S3\Input\GetObjectRequest;
use AsyncAws\S3\S3Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The files of the exports in the private bucket of Garage (R1, E7, E10): the object key is the job's id. The file is
 * written as a multipart upload whose metadata (name, type, no-store) Garage returns with the GET, because it ignores
 * the response-* parameters of a signed URL (spec, "Pomiar"). The download URL is signed for the public address of
 * Garage, so the file never passes through PHP.
 */
final readonly class GarageExportFiles implements ExportFiles
{
    private const int DOWNLOAD_SECONDS = 60;

    public function __construct(
        #[Autowire(service: 'app.s3_client')]
        private S3Client $s3,
        #[Autowire(service: 'app.s3_public_presigner')]
        private S3Client $presigner,
        #[Autowire('%app.exports_bucket%')]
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
            'ContentDisposition' => \sprintf('attachment; filename="%s"', $fileName),
            'CacheControl' => 'no-store',
        ]);

        return $upload->getUploadId() ?? throw new \UnexpectedValueException('Garage started an upload without an id.');
    }

    /**
     * @param resource $body
     *
     * @return string the ETag of the part
     */
    public function uploadPart(string $jobId, string $uploadId, int $number, $body): string
    {
        $part = $this->s3->uploadPart([
            'Bucket' => $this->bucket,
            'Key' => $jobId,
            'UploadId' => $uploadId,
            'PartNumber' => $number,
            'Body' => $body,
        ]);

        return $part->getEtag() ?? throw new \UnexpectedValueException('Garage accepted a part without an ETag.');
    }

    /**
     * @param array<array-key, string> $parts number => ETag
     */
    public function complete(string $jobId, string $uploadId, array $parts): void
    {
        ksort($parts);
        $list = [];
        foreach ($parts as $number => $etag) {
            $list[] = ['PartNumber' => (int) $number, 'ETag' => $etag];
        }
        $this->s3->completeMultipartUpload([
            'Bucket' => $this->bucket,
            'Key' => $jobId,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $list],
        ])->resolve();
    }

    public function abort(string $jobId, string $uploadId): void
    {
        $this->s3->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $jobId, 'UploadId' => $uploadId])->resolve();
    }

    public function downloadUrl(string $jobId): string
    {
        return $this->presigner->presign(
            new GetObjectRequest(['Bucket' => $this->bucket, 'Key' => $jobId]),
            new \DateTimeImmutable(\sprintf('+%d seconds', self::DOWNLOAD_SECONDS)),
        );
    }

    public function discard(string $jobId, ?string $uploadId): void
    {
        if (null !== $uploadId) {
            $this->abortQuietly($jobId, $uploadId);
        }
        // Deleting a missing object succeeds in S3.
        $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $jobId])->resolve();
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
            if (null === $key || null === $modified || $modified >= $before || $keep($key, null)) {
                continue;
            }
            $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $key])->resolve();
            ++$removed;
        }

        return $removed;
    }

    /**
     * An upload that is already gone (completed, aborted by another copy) is not an error of the clean-up.
     */
    private function abortQuietly(string $key, string $uploadId): void
    {
        try {
            $this->abort($key, $uploadId);
        } catch (\AsyncAws\Core\Exception\Http\ClientException $exception) {
            if (404 !== $exception->getResponse()->getStatusCode()) {
                throw $exception;
            }
        }
    }
}
