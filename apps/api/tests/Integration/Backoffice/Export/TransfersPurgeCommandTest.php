<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Export;

use App\Backoffice\Application\Export\CreateExport;
use App\Backoffice\Application\Export\ExportBatch;
use App\Backoffice\Infrastructure\Export\ExportBatchHandler;
use App\Tests\Support\Export\NumbersExportSource;
use AsyncAws\S3\S3Client;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * `backoffice:transfers:purge` (docs/features/csv-transfer/spec.md, R2): a job a year after its creation goes with its
 * file and its audit; a younger one stays.
 */
final class TransfersPurgeCommandTest extends KernelTestCase
{
    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $id) {
            $this->s3()->deleteObject(['Bucket' => 'exports-test', 'Key' => $id])->resolve();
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
