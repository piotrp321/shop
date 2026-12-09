<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Import;

use App\Backoffice\Application\Import\ImportUploadIncomplete;
use App\Backoffice\Infrastructure\Import\GarageImportFiles;
use App\Tests\Support\Import\ImportUploads;
use AsyncAws\S3\S3Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The files of the imports in the test bucket of Garage (docs/features/csv-transfer/spec.md, I1, I13, S6): the parts
 * go to presigned addresses as the browser sends them, Garage checks the SHA-256 of each, and the batches read ranges.
 */
final class GarageImportFilesTest extends KernelTestCase
{
    private string $id;

    protected function setUp(): void
    {
        $this->id = Uuid::v7()->toRfc4122();
    }

    protected function tearDown(): void
    {
        $this->files()->discard($this->id, null);
        parent::tearDown();
    }

    public function testAFileSentByPartsWithTheirSumsIsCompletedAndReadByRanges(): void
    {
        // Every part but the last has at least 5 MiB, the minimum of S3.
        $first = str_repeat('a', 5 * 1024 * 1024);
        $second = "sku;cena\nX;1,00\n";
        $files = $this->files();
        $upload = $files->createUpload($this->id, 'ceny żółte.csv');

        $etags = [];
        foreach ([1 => $first, 2 => $second] as $number => $content) {
            $url = $files->partUrl($this->id, $upload, $number, ImportUploads::sha256($content));
            $etags[$number] = ImportUploads::put($url, $content, ImportUploads::sha256($content));
        }
        $files->complete($this->id, $upload, [2 => $etags[2], 1 => $etags[1]]);

        self::assertSame(\strlen($first) + \strlen($second), $files->size($this->id));
        $range = $files->read($this->id, \strlen($first), 9);
        self::assertSame("sku;cena\n", stream_get_contents($range));
        $head = $this->s3()->headObject(['Bucket' => 'imports-test', 'Key' => $this->id]);
        self::assertSame('no-store', $head->getCacheControl());
        self::assertStringContainsString("filename*=UTF-8''ceny%20%C5%BC%C3%B3%C5%82te.csv", (string) $head->getContentDisposition());
    }

    public function testAPartWhoseContentHasAnotherSumIsRefusedByGarage(): void
    {
        $files = $this->files();
        $upload = $files->createUpload($this->id, 'ceny.csv');
        $url = $files->partUrl($this->id, $upload, 1, ImportUploads::sha256('sku;cena'));

        self::assertGreaterThanOrEqual(400, ImportUploads::status($url, 'sku;cenx', ImportUploads::sha256('sku;cena')));
        // The browser cannot send another sum than the signed one either.
        self::assertGreaterThanOrEqual(400, ImportUploads::status($url, 'sku;cenx', ImportUploads::sha256('sku;cenx')));
    }

    public function testCompletingWithAPartNeverSentIsAnIncompleteUpload(): void
    {
        $files = $this->files();
        $upload = $files->createUpload($this->id, 'ceny.csv');

        $this->expectException(ImportUploadIncomplete::class);
        $files->complete($this->id, $upload, [1 => '"0123456789abcdef0123456789abcdef"']);
    }

    public function testTheReportIsWrittenAgainInPlaceAndDiscardedWithTheSource(): void
    {
        $files = $this->files();
        foreach (['first', 'second'] as $content) {
            $body = fopen('php://memory', 'w+');
            \assert(false !== $body);
            fwrite($body, $content);
            rewind($body);
            $files->writeReport($this->id, 'ceny-bledy.csv', $body);
        }
        self::assertStringContainsString('/imports-test/'.$this->id.'.errors', $files->reportUrl($this->id));
        self::assertSame('second', $this->s3()->getObject(['Bucket' => 'imports-test', 'Key' => $this->id.'.errors'])->getBody()->getContentAsString());

        $files->discard($this->id, null);

        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'imports-test', 'Prefix' => $this->id])->getContents()));
    }

    private function files(): GarageImportFiles
    {
        $files = self::getContainer()->get(GarageImportFiles::class);
        \assert($files instanceof GarageImportFiles);

        return $files;
    }

    private function s3(): S3Client
    {
        $s3 = self::getContainer()->get('app.s3_client');
        \assert($s3 instanceof S3Client);

        return $s3;
    }
}
