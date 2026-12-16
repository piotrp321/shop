<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Export;

use App\Backoffice\Application\Export\CreateExport;
use App\Backoffice\Application\Export\ExportBatch;
use App\Backoffice\Application\Import\CreateImport;
use App\Backoffice\Infrastructure\Export\ExportBatchHandler;
use App\Tests\Support\Export\NumbersExportSource;
use AsyncAws\S3\S3Client;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * `backoffice:transfers:purge` (docs/features/csv-transfer/spec.md, R2, I1, I4): a job a year after its creation goes
 * with its file and its audit; a younger one stays. An import left without its file for a day or unapproved for a week
 * is cancelled, its upload aborted. A file left by a failed or cancelled export is swept; the history stays.
 */
final class TransfersPurgeCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    /** @var list<string> */
    private array $created = [];
    /** @var list<string> */
    private array $imports = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $id) {
            $this->s3()->deleteObject(['Bucket' => 'exports-test', 'Key' => $id])->resolve();
        }
        foreach ($this->imports as $id) {
            foreach ($this->uploadsOf($id) as $uploadId) {
                $this->s3()->abortMultipartUpload(['Bucket' => 'imports-test', 'Key' => $id, 'UploadId' => $uploadId])->resolve();
            }
        }
        parent::tearDown();
    }

    public function testAnExpiredJobGoesWithItsFileAndAuditAndAYoungerOneStays(): void
    {
        $expired = $this->completed();
        $kept = $this->completed();
        $connection = $this->connection();
        $connection->executeStatement("UPDATE backoffice_export SET expires_at = now() - interval '1 minute' WHERE id = ?", [$expired]);
        $connection->executeStatement("INSERT INTO backoffice_transfer_audit (id, transfer_id, file, staff_id, staff_name, at) VALUES (?, ?, 'export', 's', 'Ewa', now())", [Uuid::v7()->toRfc4122(), $expired]);

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('backoffice:transfers:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Expired jobs removed: 1,', $tester->getDisplay());
        self::assertSame([$kept], $connection->fetchFirstColumn('SELECT id FROM backoffice_export WHERE id IN (?, ?)', [$expired, $kept]));
        self::assertSame([], $connection->fetchFirstColumn('SELECT id FROM backoffice_transfer_audit WHERE transfer_id = ?', [$expired]));
        self::assertSame([], iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'exports-test', 'Prefix' => $expired])->getContents()));
        self::assertCount(1, iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'exports-test', 'Prefix' => $kept])->getContents()));
    }

    public function testTheFileOfAFailedOrCancelledExportIsSweptAndTheFileOfACompletedOrActiveOneStays(): void
    {
        $completed = $this->completed();
        $failed = $this->completed();
        $cancelled = $this->completed();
        $running = $this->completed();
        $connection = $this->connection();
        // The batch completed the object in Garage, but its removal after the refusal never happened (R5) …
        $connection->executeStatement("UPDATE backoffice_export SET status = 'failed', size = 0 WHERE id = ?", [$failed]);
        $connection->executeStatement("UPDATE backoffice_export SET status = 'cancelled' WHERE id = ?", [$cancelled]);
        // … while an active job may hold its completed object before its status is written.
        $connection->executeStatement("UPDATE backoffice_export SET status = 'running' WHERE id = ?", [$running]);
        // The sweep takes only objects older than an hour.
        self::mockTime(new \DateTimeImmutable('+2 hours'));

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('backoffice:transfers:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        foreach ([$completed => 1, $failed => 0, $cancelled => 0, $running => 1] as $id => $objects) {
            self::assertCount($objects, iterator_to_array($this->s3()->listObjectsV2(['Bucket' => 'exports-test', 'Prefix' => $id])->getContents()), $id);
        }
        self::assertCount(4, $connection->fetchFirstColumn('SELECT id FROM backoffice_export WHERE id IN (?, ?, ?, ?)', [$completed, $failed, $cancelled, $running]), 'The jobs stay in the history.');
    }

    public function testAnImportWithoutItsFileForADayOrUnapprovedForAWeekIsCancelledAndAnExpiredOneIsRemoved(): void
    {
        $connection = $this->connection();
        [$late, $fresh, $unapproved, $waiting, $expired] = array_map(fn (): string => $this->pendingImport(), range(1, 5));
        $connection->executeStatement("UPDATE backoffice_import SET created_at = now() - interval '25 hours' WHERE id = ?", [$late]);
        $connection->executeStatement("UPDATE backoffice_import SET status = 'awaiting_approval', validated_at = now() - interval '8 days' WHERE id = ?", [$unapproved]);
        $connection->executeStatement("UPDATE backoffice_import SET status = 'awaiting_approval', validated_at = now() - interval '6 days' WHERE id = ?", [$waiting]);
        $connection->executeStatement("UPDATE backoffice_import SET expires_at = now() - interval '1 minute' WHERE id = ?", [$expired]);

        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('backoffice:transfers:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $statuses = $connection->fetchAllKeyValue('SELECT id, status FROM backoffice_import WHERE id IN (?)', [[$late, $fresh, $unapproved, $waiting, $expired]], [ArrayParameterType::STRING]);
        ksort($statuses);
        $expected = [$late => 'cancelled', $fresh => 'pending', $unapproved => 'cancelled', $waiting => 'awaiting_approval'];
        ksort($expected);
        self::assertSame($expected, $statuses);
        $told = $connection->fetchFirstColumn("SELECT subject_id FROM backoffice_notification WHERE type = 'import_cancelled' AND recipient_staff_id LIKE 'kc-purge-%' AND subject_id IN (?) ORDER BY subject_id", [[$late, $fresh, $unapproved, $waiting]], [ArrayParameterType::STRING]);
        $cancelled = [$late, $unapproved];
        sort($cancelled);
        self::assertSame($cancelled, $told, 'the owner of an import given up on is told');
        self::assertSame([], $this->uploadsOf($late));
        self::assertSame([], $this->uploadsOf($expired));
        self::assertCount(1, $this->uploadsOf($fresh));
    }

    private function pendingImport(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->imports[] = $id;
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        // Each job has its own author: a staff member has at most two active imports (W2).
        $bus->dispatch(new CreateImport($id, 'prices', 'ceny.csv', 100, 'kc-purge-'.$id, 'Ewa', null));

        return $id;
    }

    /**
     * @return list<string>
     */
    private function uploadsOf(string $id): array
    {
        $uploads = [];
        foreach ($this->s3()->listMultipartUploads(['Bucket' => 'imports-test', 'Prefix' => $id])->getUploads() as $upload) {
            $uploads[] = (string) $upload->getUploadId();
        }

        return $uploads;
    }

    private function completed(): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->created[] = $id;
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new CreateExport($id, NumbersExportSource::TYPE, ['count' => '1'], 'kc-purge', 'Ewa'));
        $transport = self::getContainer()->get('messenger.transport.jobs');
        \assert($transport instanceof InMemoryTransport);
        $handler = self::getContainer()->get(ExportBatchHandler::class);
        \assert($handler instanceof ExportBatchHandler);
        while ([] !== $sent = $transport->getSent()) {
            $transport->reset();
            $message = $sent[0]->getMessage();
            \assert($message instanceof ExportBatch);
            $handler($message);
        }

        return $id;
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
