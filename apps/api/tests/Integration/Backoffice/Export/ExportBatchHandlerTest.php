<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Export;

use App\Backoffice\Application\Export\CancelExport;
use App\Backoffice\Application\Export\CreateExport;
use App\Backoffice\Application\Export\ExportBatch;
use App\Backoffice\Application\Export\ExportStatus;
use App\Backoffice\Infrastructure\Export\DbalExportJobs;
use App\Backoffice\Infrastructure\Export\ExportBatchHandler;
use App\Backoffice\Infrastructure\Export\FailExportOnLastAttempt;
use App\Backoffice\Infrastructure\Export\LeaseState;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportSnapshotLost;
use App\Tests\Support\Export\NumbersExportSource;
use AsyncAws\S3\S3Client;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * The batches of an export job (docs/features/csv-transfer/spec.md, E7, E9) on the database and the test bucket of
 * Garage, with the test source NumbersExportSource (rows of 30 bytes; the tests have parts of 64 bytes and pages of 2).
 * The messages of the `jobs` transport (in memory in `test`) are handled one by one as the worker would.
 */
final class ExportBatchHandlerTest extends KernelTestCase
{
    private const string STAFF = 'kc-export-staff';

    /** @var list<string> */
    private array $created = [];

    /** @var list<string> completed jobs without a file that take the room of the other tests */
    private array $fillers = [];

    protected function setUp(): void
    {
        NumbersExportSource::reset();
        $this->jobsTransport()->reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->fillers as $id) {
            $this->connection()->executeStatement('DELETE FROM backoffice_export WHERE id = ?', [$id]);
        }
        foreach ($this->created as $id) {
            $this->s3()->deleteObject(['Bucket' => 'exports-test', 'Key' => $id])->resolve();
        }
        parent::tearDown();
    }

    public function testTheFileHoldsTheHeaderAndEveryRowAcrossSeveralParts(): void
    {
        $id = $this->create(['count' => '7']);

        $this->drain();

        $job = $this->row($id);
        self::assertSame(ExportStatus::Completed->value, $job['status']);
        self::assertSame(7, $job['rows']);
        self::assertNull($job['upload_id']);
        self::assertNull($job['cursor']);
        self::assertCount(3, $this->parts($job));
        $expected = CsvFormat::BOM."n\r\n";
        for ($n = 1; $n <= 7; ++$n) {
            $expected .= str_pad((string) $n, 28, '0', \STR_PAD_LEFT)."\r\n";
        }
        self::assertSame($expected, $this->file($id));
        self::assertSame(\strlen($expected), $job['size']);
        self::assertCount(1, NumbersExportSource::$closed, 'The snapshot is closed once, after the completion.');
        self::assertNotNull($job['started_at']);
        self::assertNotNull($job['finished_at']);
    }

    public function testABatchWithoutRowsCompletesTheFileWithoutAnEmptyPart(): void
    {
        // 6 rows end exactly with the second part: the third batch reads an empty page.
        $id = $this->create(['count' => '6']);

        $handled = $this->drain();

        self::assertSame(3, $handled);
        $job = $this->row($id);
        self::assertSame(ExportStatus::Completed->value, $job['status']);
        self::assertSame(6, $job['rows']);
        self::assertCount(2, $this->parts($job));
        self::assertSame(6 + 6 * 30, \strlen($this->file($id)));
    }

    public function testAnExportWithoutMatchesIsAFileWithTheHeaderOnly(): void
    {
        $id = $this->create(['count' => '0']);

        $this->drain();

        self::assertSame(ExportStatus::Completed->value, $this->row($id)['status']);
        self::assertSame(CsvFormat::BOM."n\r\n", $this->file($id));
    }

    public function testACancelledJobIsCleanedUpByItsNextBatch(): void
    {
        $id = $this->create(['count' => '9']);
        $this->handleNext();
        $uploadId = $this->row($id)['upload_id'];
        self::assertIsString($uploadId);

        $this->commandBus()->dispatch(new CancelExport($id));
        $this->drain();

        $job = $this->row($id);
        self::assertSame(ExportStatus::Cancelled->value, $job['status']);
        self::assertNull($job['upload_id']);
        self::assertNull($job['cursor']);
        self::assertSame([], $this->uploadsOf($id), 'The upload is aborted.');
        self::assertCount(1, NumbersExportSource::$closed);
        self::assertSame([], $this->jobsTransport()->getSent(), 'The chain ends.');
    }

    public function testACancellationBetweenThePagesOfABatchStopsItBeforeTheNextPageAndThePart(): void
    {
        // The first batch is one page (the header and 2 rows fill a part); the second would read 2 pages.
        $id = $this->create(['count' => '9']);
        $this->handleNext();
        NumbersExportSource::$afterPage = function (int $first) use ($id): void {
            if (3 === $first) {
                $this->commandBus()->dispatch(new CancelExport($id));
            }
        };

        $this->handleNext();

        self::assertSame([1, 3], NumbersExportSource::$pages, 'The renewal after the page sees the cancellation: no next page.');
        $job = $this->row($id);
        self::assertSame(ExportStatus::Cancelled->value, $job['status']);
        self::assertNull($job['upload_id']);
        self::assertSame([], $this->uploadsOf($id), 'The upload is aborted.');
        self::assertCount(1, NumbersExportSource::$closed);
        self::assertSame([], $this->jobsTransport()->getSent(), 'The chain ends.');
    }

    public function testASecondCopyOfABatchUnderALiveLeaseDoesNothing(): void
    {
        $id = $this->create(['count' => '9']);
        $claim = $this->jobs()->claim($id, 0, 240);
        self::assertNotNull($claim);

        $this->handler()(new ExportBatch($id, 0));

        self::assertSame([], NumbersExportSource::$pages, 'The second copy read nothing.');
        self::assertSame(0, $this->row($id)['next_batch']);
    }

    public function testACopyWithAnExpiredLeaseIsReplacedAndItsLateWriteIsRefused(): void
    {
        $id = $this->create(['count' => '9']);
        $stale = $this->jobs()->claim($id, 0, 240);
        self::assertNotNull($stale);
        $this->connection()->executeStatement("UPDATE backoffice_export SET claimed_until = now() - interval '1 second' WHERE id = ?", [$id]);

        $this->handler()(new ExportBatch($id, 0));

        self::assertSame(1, $this->row($id)['next_batch']);
        self::assertSame(LeaseState::Lost, $this->connection()->transactional(fn (): LeaseState => $this->jobs()->advance($id, $stale->token, ['next' => 1], [], 0, 0, 1)));
        self::assertSame(LeaseState::Lost, $this->jobs()->renew($id, $stale->token, 240));
        self::assertSame(1, $this->row($id)['next_batch']);
    }

    public function testAStaleBatchNumberDoesNothing(): void
    {
        $id = $this->create(['count' => '9']);
        $this->handleNext();

        $this->handler()(new ExportBatch($id, 0));

        self::assertSame(1, $this->row($id)['next_batch']);
        self::assertCount(1, $this->jobsTransport()->getSent(), 'Only the next batch is queued.');
    }

    public function testAFailedAttemptGivesTheLeaseBackForTheRetry(): void
    {
        $id = $this->create(['count' => '9', 'loseSnapshotAfter' => '1']);
        $this->handleNext();

        try {
            $this->handleNext();
            self::fail('The lost snapshot fails the batch.');
        } catch (ExportSnapshotLost) {
        }

        self::assertNull($this->row($id)['claimed_until']);
        self::assertNotNull($this->jobs()->claim($id, 1, 240), 'The retry claims the batch at once.');
    }

    public function testAJobOfATypeWithoutASourceGivesTheLeaseBackSoThatTheLastAttemptEndsIt(): void
    {
        $id = $this->create(['count' => '9']);
        $this->connection()->executeStatement("UPDATE backoffice_export SET type = 'gone' WHERE id = ?", [$id]);

        try {
            $this->handleNext();
            self::fail('A type without a source fails the batch.');
        } catch (\InvalidArgumentException) {
        }

        self::assertNull($this->row($id)['claimed_until'], 'The retry and the last attempt reach the job instead of being dropped under the lease.');
    }

    public function testTheLastFailureEndsTheJobWithThePolishMessageAndCleansUp(): void
    {
        $id = $this->create(['count' => '9', 'loseSnapshotAfter' => '1']);
        $this->handleNext();
        $envelope = $this->jobsTransport()->getSent()[0];
        $failure = new ExportSnapshotLost('The snapshot of the test source is gone.');
        try {
            $this->handleNext();
        } catch (ExportSnapshotLost $exception) {
            $failure = $exception;
        }

        $this->listener()(new WorkerMessageFailedEvent($envelope, 'jobs', $failure));

        $job = $this->row($id);
        self::assertSame(ExportStatus::Failed->value, $job['status']);
        self::assertSame(ExportSnapshotLost::POLISH, $job['error']);
        self::assertNull($job['upload_id']);
        self::assertSame([], $this->uploadsOf($id));
        self::assertCount(1, NumbersExportSource::$closed);
    }

    public function testAFailureThatWillBeRetriedChangesNothing(): void
    {
        $id = $this->create(['count' => '9']);
        $event = new WorkerMessageFailedEvent(new Envelope(new ExportBatch($id, 0)), 'jobs', new \RuntimeException('Garage is down.'));
        $event->setForRetry();

        $this->listener()($event);

        self::assertSame(ExportStatus::Pending->value, $this->row($id)['status']);
    }

    public function testAFileBeyondTheRoomOfAllFilesFailsItsJobAndLeavesNoFile(): void
    {
        // 7 rows are parts of 66, 60 and 60 bytes: the first fits into the room, the second does not.
        $this->leaveRoom(100);
        $id = $this->create(['count' => '7']);

        $this->drain();

        $job = $this->row($id);
        self::assertSame(ExportStatus::Failed->value, $job['status']);
        self::assertSame(ExportBatchHandler::STORAGE_FULL, $job['error']);
        self::assertSame(66, $job['size'], 'The refused part is not counted.');
        self::assertNull($job['upload_id']);
        self::assertSame([], $this->uploadsOf($id), 'The upload is aborted.');
        self::assertCount(1, NumbersExportSource::$closed);
        self::assertSame(0, $this->jobs()->storageUsed() - $this->usedByOthers(), 'A failed job takes no room.');
    }

    public function testTwoExportsAtOnceCountEachOtherAndAFailedOneFreesItsRoom(): void
    {
        // Each file has 96 bytes (parts of 66 and 30): one fits into the room of 150, two do not.
        $this->leaveRoom(150);
        $first = $this->create(['count' => '3']);
        $second = $this->create(['count' => '3']);

        // The first parts of both (66 + 66), then the last ones: the first job would take 96 + 66.
        $this->handleQueued();
        $this->handleQueued();

        $failed = $this->row($first);
        self::assertSame(ExportStatus::Failed->value, $failed['status']);
        self::assertSame(ExportBatchHandler::STORAGE_FULL, $failed['error']);
        self::assertSame([], $this->uploadsOf($first));
        $this->assertNoObject($first);
        $completed = $this->row($second);
        self::assertSame(ExportStatus::Completed->value, $completed['status'], 'The room of the failed job is free again.');
        self::assertSame(96, \strlen($this->file($second)));
    }

    public function testTheWriteOfASizeWaitsForTheOtherWritesOfASize(): void
    {
        $id = $this->create(['count' => '7']);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection()->getParams();
        $other = DriverManager::getConnection($params);
        $other->beginTransaction();
        // What a batch of another export holds while it records its size.
        $other->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('backoffice_export:room', 0))");
        $this->connection()->executeStatement("SET lock_timeout = '200ms'");
        try {
            $this->handleNext();
            self::fail('The batch records its size only after the other write.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState(), 'The lock timeout, not another error.');
        } finally {
            $this->connection()->executeStatement('RESET lock_timeout');
            $other->rollBack();
            $other->close();
        }

        self::assertSame(0, $this->row($id)['size'], 'Nothing is recorded while the other write holds the lock.');
    }

    /**
     * @param array<string, string> $filters
     */
    private function create(array $filters): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->commandBus()->dispatch(new CreateExport($id, NumbersExportSource::TYPE, $filters, self::STAFF, 'Ewa Eksport'));
        $this->created[] = $id;

        return $id;
    }

    /**
     * A completed job without a file that leaves exactly $bytes of the room of all files (R5) to the test.
     */
    private function leaveRoom(int $bytes): void
    {
        $limit = self::getContainer()->getParameter('app.exports.storage_limit');
        \assert(\is_int($limit));
        $id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable();
        $this->jobs()->create($id, NumbersExportSource::TYPE, 'kc-export-filler', 'Ewa Eksport', [], [], 'filler.csv', $now, $now->modify('+1 year'));
        $this->connection()->executeStatement("UPDATE backoffice_export SET status = 'completed', size = ? WHERE id = ?", [$limit - $this->jobs()->storageUsed() - $bytes, $id]);
        $this->fillers[] = $id;
    }

    /**
     * The room taken by the jobs that are not this test's.
     */
    private function usedByOthers(): int
    {
        $used = $this->connection()->fetchOne(
            "SELECT coalesce(sum(size), 0) FROM backoffice_export WHERE status IN ('pending', 'running', 'completed') AND id NOT IN (?)",
            [$this->created],
            [ArrayParameterType::STRING],
        );
        \assert(\is_int($used) || \is_string($used));

        return (int) $used;
    }

    /**
     * Handles the batches queued now, in their order; the next batches they send wait for the next call.
     */
    private function handleQueued(): void
    {
        $transport = $this->jobsTransport();
        $queued = $transport->getSent();
        $transport->reset();
        foreach ($queued as $envelope) {
            $message = $envelope->getMessage();
            \assert($message instanceof ExportBatch);
            ($this->handler())($message);
        }
    }

    private function assertNoObject(string $id): void
    {
        $objects = $this->s3()->listObjectsV2(['Bucket' => 'exports-test', 'Prefix' => $id])->getContents();
        self::assertSame([], iterator_to_array($objects, false), 'The completed object is deleted.');
    }

    /**
     * Handles the queued batches until none is left.
     */
    private function drain(): int
    {
        $handled = 0;
        while ([] !== $this->jobsTransport()->getSent()) {
            $this->handleNext();
            ++$handled;
            self::assertLessThan(50, $handled);
        }

        return $handled;
    }

    private function handleNext(): void
    {
        $transport = $this->jobsTransport();
        $envelope = $transport->getSent()[0] ?? self::fail('No batch is queued.');
        $transport->reset();
        $message = $envelope->getMessage();
        \assert($message instanceof ExportBatch);
        ($this->handler())($message);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        $row = $this->connection()->fetchAssociative('SELECT status, rows, size, upload_id, cursor, parts, next_batch, claimed_until, error, started_at, finished_at FROM backoffice_export WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array<mixed>
     */
    private function parts(array $job): array
    {
        self::assertIsString($job['parts']);
        $parts = json_decode($job['parts'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($parts);

        return $parts;
    }

    private function file(string $id): string
    {
        return $this->s3()->getObject(['Bucket' => 'exports-test', 'Key' => $id])->getBody()->getContentAsString();
    }

    /**
     * @return list<string>
     */
    private function uploadsOf(string $id): array
    {
        $ids = [];
        foreach ($this->s3()->listMultipartUploads(['Bucket' => 'exports-test', 'Prefix' => $id])->getUploads() as $upload) {
            $ids[] = (string) $upload->getUploadId();
        }

        return $ids;
    }

    private function jobsTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.jobs');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
    }

    private function handler(): ExportBatchHandler
    {
        $handler = self::getContainer()->get(ExportBatchHandler::class);
        \assert($handler instanceof ExportBatchHandler);

        return $handler;
    }

    private function listener(): FailExportOnLastAttempt
    {
        $listener = self::getContainer()->get(FailExportOnLastAttempt::class);
        \assert($listener instanceof FailExportOnLastAttempt);

        return $listener;
    }

    private function jobs(): DbalExportJobs
    {
        $jobs = self::getContainer()->get(DbalExportJobs::class);
        \assert($jobs instanceof DbalExportJobs);

        return $jobs;
    }

    private function commandBus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function s3(): S3Client
    {
        $s3 = self::getContainer()->get('app.s3_client');
        \assert($s3 instanceof S3Client);

        return $s3;
    }
}
