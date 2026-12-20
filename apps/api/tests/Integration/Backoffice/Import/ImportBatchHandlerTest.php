<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Import;

use App\Backoffice\Application\Import\ApproveImport;
use App\Backoffice\Application\Import\CancelImport;
use App\Backoffice\Application\Import\CompleteImport;
use App\Backoffice\Application\Import\CreateImport;
use App\Backoffice\Application\Import\ImportBatch;
use App\Backoffice\Application\Import\ImportPhase;
use App\Backoffice\Infrastructure\Export\LeaseState;
use App\Backoffice\Infrastructure\Import\DbalImportJobs;
use App\Backoffice\Infrastructure\Import\FailImportOnLastAttempt;
use App\Backoffice\Infrastructure\Import\ImportBatchHandler;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnitPostponed;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use App\Tests\Support\Import\NumbersImportApplier;
use App\Tests\Support\StatementCounter;
use AsyncAws\S3\S3Client;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * The batches of an import job (docs/features/csv-transfer/spec.md, I2, I11, I12, I15, W3) on the database and the test
 * bucket of Garage, with the test import NumbersImportApplier. In `test` a batch reads ranges of 96 bytes and at most
 * 2 units; the messages of the `jobs` transport (in memory) are handled one by one as the worker would.
 */
final class ImportBatchHandlerTest extends KernelTestCase
{
    private const string STAFF = 'kc-import-staff';

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        NumbersImportApplier::reset();
        $this->jobsTransport()->reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $id) {
            foreach ([$id, $id.'.errors'] as $key) {
                $this->s3()->deleteObject(['Bucket' => 'imports-test', 'Key' => $key])->resolve();
            }
        }
        parent::tearDown();
    }

    public function testTheValidationChecksEveryUnitInBatchesAndTheExecutionAppliesThemOnce(): void
    {
        $id = $this->uploaded("n;grupa\n1;a\n2;a\n3;\n0;\n4;b\n5;b\n6;\n");

        $this->drain();

        $job = $this->row($id);
        self::assertSame('awaiting_approval', $job['status']);
        // The changed and unchanged counts are units (I3): groups a and b, the rows 3 and 6, and the unit of only 0.
        self::assertSame([7, 0, 4, 1], [$job['rows'], $job['invalid_rows'], $job['changed'], $job['unchanged']]);
        self::assertSame([2, 2, 1], NumbersImportApplier::$checks, 'whole units, at most 2 by a batch');
        self::assertSame([], NumbersImportApplier::$applied);

        $this->approve($id);
        $this->drain();

        self::assertSame([['1', '2'], ['3'], ['0'], ['4', '5'], ['6']], NumbersImportApplier::$applied);
        $job = $this->row($id);
        self::assertSame('completed', $job['status']);
        // The unit that changes nothing is not counted as applied.
        self::assertSame([6, 0], [$job['applied_rows'], $job['failed_rows']]);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM backoffice_import_key WHERE import_id = ?', [$id]), 'the work tables are emptied');
    }

    public function testARepeatedKeyIsAnErrorOfBothRowsAcrossBatchesAndNeitherIsApplied(): void
    {
        $id = $this->uploaded("n\n7\n8\n9\n10\n7\n101\n");
        $this->drain();

        self::assertSame([6, 3, 3], [$this->row($id)['rows'], $this->row($id)['invalid_rows'], $this->row($id)['changed']]);
        self::assertSame([
            ['2', 'n', 'Wartość 7 w kolumnie n powtarza się w wierszu 6.'],
            ['6', 'n', 'Wartość 7 w kolumnie n powtarza się w wierszu 2.'],
            ['7', 'n', 'Liczba musi wynosić od 0 do 100.'],
        ], $this->report($id));

        $this->approve($id);
        $this->drain();

        self::assertSame([['8'], ['9'], ['10']], NumbersImportApplier::$applied);
        self::assertSame(['completed_with_errors', 3, 3], [$this->row($id)['status'], $this->row($id)['applied_rows'], $this->row($id)['failed_rows']]);
    }

    public function testTheKeysOfAUnitAreRecordedInOneStatementAndTheTakenOnesNameTheRowOfTheirFirstHolder(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        \assert($counter instanceof StatementCounter);
        $id = Uuid::v4()->toRfc4122();
        $keys = array_map(static fn (int $row): ImportKey => new ImportKey('sku:K-'.$row, $row, 'sku', 'K-'.$row.' "ż"'), range(2, 11));
        $again = [new ImportKey('sku:K-3', 20, 'sku', 'k-3'), new ImportKey('sku:NEW', 20, 'sku', 'NEW')];

        $statements = $counter->executions();
        $first = $this->jobs()->recordKeys($id, $keys, 2, 10, ImportOutcome::Changed);
        $recorded = $counter->executions() - $statements;
        $second = $this->jobs()->recordKeys($id, $again, 20, 1, null);

        self::assertSame([[], 1], [$first, $recorded], 'ten keys, one statement');
        self::assertSame(['sku:K-3' => 3], $second);
        self::assertSame([], $this->jobs()->recordKeys($id, [], 30, 1, null));
        self::assertSame(
            ['key' => 'sku:K-3', 'column_name' => 'sku', 'value' => 'K-3 "ż"', 'row' => 3, 'first_row' => 2, 'rows' => 10, 'outcome' => 'changed', 'duplicate_row' => 20],
            $this->connection()->fetchAssociative('SELECT key, column_name, value, row, first_row, rows, outcome, duplicate_row FROM backoffice_import_key WHERE import_id = ? AND key = ?', [$id, 'sku:K-3']),
        );
        self::assertSame(11, $this->connection()->fetchOne('SELECT count(*) FROM backoffice_import_key WHERE import_id = ?', [$id]));
    }

    public function testARowWithTwoReasonsInOneColumnReportsBothAfterTheValidationAndAfterTheExecution(): void
    {
        $id = $this->uploaded("n\n101\n101\n5\n");
        $this->drain();
        $expected = [
            ['2', 'n', 'Liczba musi wynosić od 0 do 100. Wartość 101 w kolumnie n powtarza się w wierszu 3.'],
            ['3', 'n', 'Liczba musi wynosić od 0 do 100. Wartość 101 w kolumnie n powtarza się w wierszu 2.'],
        ];
        self::assertSame($expected, $this->report($id));

        $this->approve($id);
        $this->drain();

        self::assertSame([['5']], NumbersImportApplier::$applied);
        self::assertSame($expected, $this->report($id), 'the report of the execution keeps every reason of the validation');
    }

    public function testACopyOfABatchHandledAgainCountsNothingTwice(): void
    {
        $id = $this->uploaded("n\n1\n2\n3\n");
        $first = $this->next();

        $this->handler()($first);
        $this->handler()($first);

        self::assertSame(2, $this->row($id)['rows']);
        self::assertCount(1, $this->jobsTransport()->getSent());
        $this->drain();
        self::assertSame([3, 3], [$this->row($id)['rows'], $this->row($id)['changed']]);
    }

    public function testASecondCopyUnderALiveLeaseDoesNothingAndAnExpiredOnesLateWritesAreRefused(): void
    {
        $id = $this->uploaded("n\n1\n2\n3\n");
        $this->approveValidated($id);
        $stale = $this->jobs()->claim($id, ImportPhase::Execution, 0, 240);
        self::assertNotNull($stale);

        self::assertNull($this->jobs()->claim($id, ImportPhase::Execution, 0, 240), 'the lease is live');
        $this->connection()->executeStatement("UPDATE backoffice_import SET claimed_until = now() - interval '1 second' WHERE id = ?", [$id]);
        $this->drain();

        self::assertSame([['1'], ['2'], ['3']], NumbersImportApplier::$applied);
        self::assertSame(LeaseState::Lost, $this->jobs()->lockUnit($id, $stale->token, 0), 'the stale copy applies no unit');
        self::assertSame(LeaseState::Lost, $this->jobs()->advanceExecution($id, $stale->token, 0, 0, 1));
        self::assertSame('completed', $this->row($id)['status']);
    }

    public function testAFailedAttemptKeepsTheUnitsAppliedBeforeItAndTheRetryStartsAfterThem(): void
    {
        $id = $this->uploaded("n\n1\n2\n3\n");
        $this->approveValidated($id);
        NumbersImportApplier::$failOnce['2'] = new \RuntimeException('The database went away.');
        $batch = $this->next();

        try {
            $this->handler()($batch);
            self::fail('The failure reaches the worker.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The database went away.', $failure->getMessage());
        }
        self::assertNull($this->row($id)['claimed_until'], 'the lease is given back for the retry');
        $this->handler()($batch);
        $this->drain();

        self::assertSame([['1'], ['2'], ['3']], NumbersImportApplier::$applied);
        self::assertSame(['completed', 3], [$this->row($id)['status'], $this->row($id)['applied_rows']]);
    }

    public function testAUnitRejectedForAConflictIsTriedOnceMoreAndThenReported(): void
    {
        $id = $this->uploaded("n\n1\n2\n");
        $this->approveValidated($id);
        $conflict = new ImportUnitRejected([new ImportRowError(3, 'n', 'Ktoś zmienił tę liczbę w tym samym czasie.')], true);
        NumbersImportApplier::$failOnce['1'] = $conflict;

        $this->drain();

        self::assertSame([['1'], ['2']], NumbersImportApplier::$applied, 'the second try of a retryable rejection succeeds');
        self::assertSame('completed', $this->row($id)['status']);
    }

    public function testAfterTheExecutionTheCountsSayWhatTheWritesDidNotWhatTheValidationExpected(): void
    {
        $id = $this->uploaded("n\n1\n2\n0\n");
        $this->drain();
        self::assertSame([2, 1], [$this->row($id)['changed'], $this->row($id)['unchanged']], 'the validation expected');
        $this->approve($id);
        self::assertSame([0, 0, 0], [$this->row($id)['created'], $this->row($id)['changed'], $this->row($id)['unchanged']], 'the approval starts the counts of the writes');
        // Between the validation and the execution the data of 1 already reached the file's value, and the new unit 0 gets created.
        NumbersImportApplier::$outcomeAtApply['1'] = ImportOutcome::Unchanged;
        NumbersImportApplier::$outcomeAtApply['0'] = ImportOutcome::Created;

        $this->drain();

        $job = $this->row($id);
        self::assertSame(['completed', 1, 1, 1, 2], [$job['status'], $job['created'], $job['changed'], $job['unchanged'], $job['applied_rows']]);
    }

    public function testAUnitRejectedAtTheExecutionIsReportedAndTheOthersAreApplied(): void
    {
        $id = $this->uploaded("n\n1\n2\n");
        $this->approveValidated($id);
        NumbersImportApplier::$failOnce['1'] = new ImportUnitRejected([new ImportRowError(2, 'n', 'Liczba zniknęła.')]);

        $this->drain();

        self::assertSame([['2']], NumbersImportApplier::$applied);
        self::assertSame(['completed_with_errors', 1, 1], [$this->row($id)['status'], $this->row($id)['applied_rows'], $this->row($id)['failed_rows']]);
        self::assertStringContainsString('Liczba zniknęła.', $this->s3()->getObject(['Bucket' => 'imports-test', 'Key' => $id.'.errors'])->getBody()->getContentAsString());
    }

    public function testWhileTheEventsWaitTheExecutionTakesNoStepAndComesBackLater(): void
    {
        $id = $this->uploaded("n\n1\n");
        $this->approveValidated($id);
        $this->connection()->executeStatement(
            "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at)
             SELECT 'x', '[]', 'outbox', now(), now() FROM generate_series(1, 1000)",
        );
        $batch = $this->next();

        $this->handler()($batch);

        self::assertSame([], NumbersImportApplier::$applied);
        self::assertNull($this->row($id)['claimed_until']);
        $sent = $this->jobsTransport()->getSent();
        self::assertCount(1, $sent);
        self::assertEquals($batch, $sent[0]->getMessage());
        self::assertSame(ImportBatchHandler::WAIT_MILLISECONDS, $sent[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testAPostponedUnitKeepsTheUnitsBeforeItAndTheSameBatchComesBackLaterFromIt(): void
    {
        $id = $this->uploaded("n\n1\n2\n");
        $this->approveValidated($id);
        NumbersImportApplier::$failOnce['2'] = new ImportUnitPostponed();
        $batch = $this->next();

        $this->handler()($batch);

        self::assertSame([['1']], NumbersImportApplier::$applied);
        self::assertSame([1, 0], [$this->row($id)['applied_rows'], $this->row($id)['failed_rows']]);
        self::assertNull($this->row($id)['claimed_until']);
        $sent = $this->jobsTransport()->getSent();
        self::assertCount(1, $sent);
        self::assertEquals($batch, $sent[0]->getMessage());
        self::assertSame(ImportBatchHandler::WAIT_MILLISECONDS, $sent[0]->last(DelayStamp::class)?->getDelay());

        $this->drain();

        self::assertSame([['1'], ['2']], NumbersImportApplier::$applied);
        self::assertSame('completed', $this->row($id)['status']);
    }

    public function testACancelledValidationStopsAtItsNextBatchAndEmptiesTheWorkTables(): void
    {
        $id = $this->uploaded("n\n1\n2\n3\n4\n5\n");
        $this->handler()($this->next());
        self::assertGreaterThan(0, $this->countRows('SELECT count(*) FROM backoffice_import_key WHERE import_id = ?', [$id]));

        $this->commandBus()->dispatch(new CancelImport($id, self::STAFF, 'Ewa', null));
        $this->drain();

        self::assertSame('cancelled', $this->row($id)['status']);
        self::assertSame(2, $this->row($id)['rows']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM backoffice_import_key WHERE import_id = ?', [$id]));
    }

    public function testAUnitLongerThanARangeFailsTheJobWithThePolishReason(): void
    {
        $long = implode('', array_map(static fn (int $n): string => $n.";dluga-grupa-z-wieloma-znakami\n", range(1, 5)));
        $id = $this->uploaded("n;grupa\n".$long);

        $this->drain();

        $job = $this->row($id);
        self::assertSame('failed', $job['status']);
        self::assertIsString($job['error']);
        self::assertStringStartsWith('Wiersz 2 albo wiersze jednego produktu od niego zajmują więcej niż 0 KB.', $job['error']);
        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'imports-test', 'Prefix' => $id])->getContents()));
    }

    public function testTheLastFailureEndsTheJobWithThePolishMessageAndARetriedOneChangesNothing(): void
    {
        $id = $this->uploaded("n\n1\n");
        $envelope = new Envelope(new ImportBatch($id, ImportPhase::Validation->value, 0));
        $listener = self::getContainer()->get(FailImportOnLastAttempt::class);
        \assert($listener instanceof FailImportOnLastAttempt);

        $retried = new WorkerMessageFailedEvent($envelope, 'jobs', new \RuntimeException('x'));
        $retried->setForRetry();
        $listener($retried);
        $retriedJob = $this->row($id);
        self::assertSame('validating', $retriedJob['status']);

        $listener(new WorkerMessageFailedEvent($envelope, 'jobs', new \RuntimeException('x')));

        $failedJob = $this->row($id);
        self::assertSame(['failed', FailImportOnLastAttempt::FAILED], [$failedJob['status'], $failedJob['error']]);
        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'imports-test', 'Prefix' => $id])->getContents()));
    }

    /**
     * Creates the job, sends the file as one part and completes it: the validation's first batch is queued.
     */
    private function uploaded(string $csv): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->created[] = $id;
        $this->commandBus()->dispatch(new CreateImport($id, NumbersImportApplier::TYPE, 'liczby.csv', \strlen($csv), self::STAFF, 'Ewa', null));
        $upload = $this->jobs()->uploadOf($id);
        \assert(null !== $upload);
        $etag = $this->s3()->uploadPart(['Bucket' => 'imports-test', 'Key' => $id, 'UploadId' => $upload, 'PartNumber' => 1, 'Body' => $csv])->getEtag();
        \assert(null !== $etag);
        $this->commandBus()->dispatch(new CompleteImport($id, [1 => $etag], self::STAFF, 'Ewa', null));

        return $id;
    }

    private function approveValidated(string $id): void
    {
        $this->drain();
        $this->approve($id);
    }

    private function approve(string $id): void
    {
        self::assertSame('awaiting_approval', $this->row($id)['status']);
        $this->commandBus()->dispatch(new ApproveImport($id, self::STAFF, 'Ewa'));
    }

    private function next(): ImportBatch
    {
        $sent = $this->jobsTransport()->getSent();
        self::assertCount(1, $sent);
        $this->jobsTransport()->reset();
        $message = $sent[0]->getMessage();
        \assert($message instanceof ImportBatch);

        return $message;
    }

    private function drain(): void
    {
        for ($handled = 0; [] !== $this->jobsTransport()->getSent(); ++$handled) {
            self::assertLessThan(100, $handled);
            $this->handler()($this->next());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT status, rows, invalid_rows, created, changed, unchanged, applied_rows, failed_rows, claimed_until, error FROM backoffice_import WHERE id = ?',
            [$id],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * The rows of the report of errors in the bucket, without its BOM and header.
     *
     * @return list<list<string>>
     */
    private function report(string $id): array
    {
        $content = $this->s3()->getObject(['Bucket' => 'imports-test', 'Key' => $id.'.errors'])->getBody()->getContentAsString();
        $lines = \array_slice(explode("\r\n", rtrim($content, "\r\n")), 1);

        return array_map(static fn (string $line): array => array_map(strval(...), str_getcsv($line, ';', '"', '')), $lines);
    }

    /**
     * @param list<mixed> $params
     */
    private function countRows(string $sql, array $params): int
    {
        $count = $this->connection()->fetchOne($sql, $params);
        self::assertIsInt($count);

        return $count;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function jobs(): DbalImportJobs
    {
        $jobs = self::getContainer()->get(DbalImportJobs::class);
        \assert($jobs instanceof DbalImportJobs);

        return $jobs;
    }

    private function handler(): ImportBatchHandler
    {
        $handler = self::getContainer()->get(ImportBatchHandler::class);
        \assert($handler instanceof ImportBatchHandler);

        return $handler;
    }

    private function commandBus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    private function jobsTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.jobs');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
    }

    private function s3(): S3Client
    {
        $s3 = self::getContainer()->get('app.s3_client');
        \assert($s3 instanceof S3Client);

        return $s3;
    }
}
