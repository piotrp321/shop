<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Catalog\Application\Port\SitemapFiles;
use App\Tests\Support\FaultyHttpTransport;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\S3\S3Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The S3 client of Garage (app.s3_client) sends through its own HTTP client (`garage.client`, framework.yaml): limits for
 * files of up to 64 MB on a slow disk, and one more attempt of an idempotent request that stalled, never of a POST. The
 * shared client (OIDC discovery, the short calls of a request) keeps its 2 s and 5 s and does not retry.
 */
final class GarageHttpClientTest extends KernelTestCase
{
    private const string BUCKET = 'sitemaps-test';

    protected function tearDown(): void
    {
        $s3 = $this->s3();
        foreach ($s3->listObjectsV2(['Bucket' => self::BUCKET, 'Prefix' => 'garage-client-test/'])->getContents() as $object) {
            $s3->deleteObject(['Bucket' => self::BUCKET, 'Key' => (string) $object->getKey()])->resolve();
        }
        parent::tearDown();
    }

    public function testAWriteWhoseFirstAttemptStallsIsSentAgainWithItsWholeBody(): void
    {
        $transport = $this->transport();
        $transport->failNext('PUT');

        $this->sitemapFiles()->write('garage-client-test/products/a.xml', '<urlset>zażółć</urlset>');

        $puts = array_values(array_filter($transport->sent(), static fn (array $request): bool => 'PUT' === $request['method']));
        self::assertCount(2, $puts, 'The stalled PUT is sent once more.');
        foreach ($puts as $put) {
            self::assertSame(30.0, $put['timeout']);
            // 300 s is the budget of the whole call: the second attempt gets what is left of it (AsyncContext::replaceRequest).
            self::assertEqualsWithDelta(300.0, $put['max_duration'] ?? 0.0, 5.0);
        }
        $object = $this->s3()->getObject(['Bucket' => self::BUCKET, 'Key' => 'garage-client-test/products/a.xml']);
        self::assertSame('<urlset>zażółć</urlset>', $object->getBody()->getContentAsString());
    }

    public function testAStreamedPartWhoseFirstAttemptStallsIsSentAgainFromItsStart(): void
    {
        // A part of an export is a php://temp stream (ExportBatchHandler): the retry must send it whole, not what is left of it.
        $s3 = $this->s3();
        $key = 'garage-client-test/streamed';
        $uploadId = (string) $s3->createMultipartUpload(['Bucket' => self::BUCKET, 'Key' => $key])->getUploadId();
        $content = str_repeat("wiersz;zażółć\n", 50_000);
        $body = fopen('php://temp', 'w+');
        self::assertNotFalse($body);
        fwrite($body, $content);
        rewind($body);
        $transport = $this->transport();
        $transport->failNext('PUT');

        $etag = (string) $s3->uploadPart(['Bucket' => self::BUCKET, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => 1, 'Body' => $body])->getEtag();
        $s3->completeMultipartUpload([
            'Bucket' => self::BUCKET, 'Key' => $key, 'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => [['PartNumber' => 1, 'ETag' => $etag]]],
        ])->resolve();

        self::assertCount(2, array_filter($transport->sent(), static fn (array $request): bool => 'PUT' === $request['method']));
        self::assertSame($content, $s3->getObject(['Bucket' => self::BUCKET, 'Key' => $key])->getBody()->getContentAsString());
    }

    public function testAPostToGarageIsNeverSentTwice(): void
    {
        $transport = $this->transport();
        $transport->failNext('POST');

        try {
            $this->s3()->createMultipartUpload(['Bucket' => self::BUCKET, 'Key' => 'garage-client-test/multipart'])->resolve();
            self::fail('The stalled POST must fail.');
        } catch (NetworkException) {
        }

        self::assertCount(1, array_filter($transport->sent(), static fn (array $request): bool => 'POST' === $request['method']));
    }

    public function testTheSharedClientKeepsItsShortLimitsAndDoesNotRetry(): void
    {
        $transport = $this->transport();
        $transport->failNext('GET');
        $client = self::getContainer()->get('http_client');
        self::assertInstanceOf(HttpClientInterface::class, $client);

        try {
            $client->request('GET', (string) getenv('GARAGE_S3_ENDPOINT').'/garage-client-test')->getStatusCode();
            self::fail('The stalled GET must fail.');
        } catch (TransportExceptionInterface $e) {
            self::assertStringContainsString('Idle timeout reached', $e->getMessage());
        }

        $sent = $transport->sent();
        self::assertCount(1, $sent);
        // No limit of its own: the defaults of the transport (2 s idle, 5 s in all) apply.
        self::assertNull($sent[0]['timeout']);
        self::assertNull($sent[0]['max_duration']);
    }

    private function transport(): FaultyHttpTransport
    {
        $transport = self::getContainer()->get(FaultyHttpTransport::class);
        self::assertInstanceOf(FaultyHttpTransport::class, $transport);
        $transport->reset();

        return $transport;
    }

    private function sitemapFiles(): SitemapFiles
    {
        $files = self::getContainer()->get(SitemapFiles::class);
        self::assertInstanceOf(SitemapFiles::class, $files);

        return $files;
    }

    private function s3(): S3Client
    {
        $client = self::getContainer()->get('app.s3_client');
        self::assertInstanceOf(S3Client::class, $client);

        return $client;
    }
}
