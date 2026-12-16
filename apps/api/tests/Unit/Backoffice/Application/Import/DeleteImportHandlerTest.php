<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application\Import;

use App\Backoffice\Application\Import\CancelImport;
use App\Backoffice\Application\Import\CancelImportHandler;
use App\Backoffice\Application\Import\DeleteImport;
use App\Backoffice\Application\Import\DeleteImportHandler;
use App\Backoffice\Application\Import\ImportFiles;
use App\Backoffice\Application\Import\ImportJob;
use App\Backoffice\Application\Import\ImportJobs;
use App\Backoffice\Application\Import\ImportStatus;
use App\Backoffice\Application\Import\ImportStillActive;
use App\Backoffice\Application\Import\ImportTypes;
use App\Backoffice\Application\Export\ExportJobs;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Tests\Support\Audit\RecordingAuditTrail;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A job awaiting the approval is not active, but an approval may start it between a read and the removal: the
 * removal decides on the status read under the lock of the job's row (docs/features/csv-transfer/spec.md, R3, I15).
 * The audit entry is written before the files go, and an approved job keeps the counts of its execution in it
 * (docs/features/audit-log/spec.md, "Zapis (D2)").
 */
final class DeleteImportHandlerTest extends TestCase
{
    private const string ID = '0193a1a0-0000-7000-8000-000000000001';

    public function testAJobApprovedBeforeTheLockIsNotRemoved(): void
    {
        $jobs = $this->createMock(ImportJobs::class);
        $jobs->method('lockStatus')->willReturn(ImportStatus::Running);
        $jobs->expects(self::never())->method('delete');
        $files = $this->createMock(ImportFiles::class);
        $files->expects(self::never())->method('discard');

        $this->expectException(ImportStillActive::class);
        new DeleteImportHandler($jobs, $files, $this->createStub(ImportTypes::class), new RecordingAuditTrail())(new DeleteImport(self::ID));
    }

    public function testAFailedAuditEntryLeavesTheFiles(): void
    {
        $jobs = $this->createStub(ImportJobs::class);
        $jobs->method('lockStatus')->willReturn(ImportStatus::Completed);
        $jobs->method('find')->willReturn(self::job(approved: true));
        $files = $this->createMock(ImportFiles::class);
        $files->expects(self::never())->method('discard');
        $audit = new class implements AuditTrail {
            public function record(AuditChange $change): void
            {
                throw new \RuntimeException('The audit trail is down.');
            }

            public function noChange(): void
            {
            }
        };

        $this->expectException(\RuntimeException::class);
        new DeleteImportHandler($jobs, $files, $this->createStub(ImportTypes::class), $audit)(new DeleteImport(self::ID));
    }

    public function testTheEntryOfARemovedApprovedJobHasTheCountsOfItsExecution(): void
    {
        $audit = new RecordingAuditTrail();
        foreach ([true, false] as $approved) {
            $jobs = $this->createStub(ImportJobs::class);
            $jobs->method('lockStatus')->willReturn(ImportStatus::Cancelled);
            $jobs->method('find')->willReturn(self::job($approved));
            new DeleteImportHandler($jobs, $this->createStub(ImportFiles::class), $this->createStub(ImportTypes::class), $audit)(new DeleteImport(self::ID));
        }

        self::assertSame(
            [['created' => 3, 'changed' => 2, 'unchanged' => 1, 'applied' => 6, 'failed' => 1], null],
            array_map(static fn (AuditChange $change): ?array => $change->summary, $audit->changes),
            'Before the approval the counts are what the validation expected, so the entry has none.',
        );
    }

    public function testTheEntryOfARunningJobCancelledHasTheCountsAppliedSoFar(): void
    {
        $jobs = $this->createStub(ImportJobs::class);
        $jobs->method('cancel')->willReturn(ImportStatus::Running);
        $jobs->method('find')->willReturn(self::job(approved: true));
        $audit = new RecordingAuditTrail();

        new CancelImportHandler($jobs, $this->createStub(ImportFiles::class), $this->createStub(ExportJobs::class), new MockClock(), $this->createStub(ImportTypes::class), $audit)(
            new CancelImport(self::ID, 'f05dcc92-3f9f-41ba-a905-5325ece4a239', 'admin', '10.0.0.1'),
        );

        self::assertSame([['created' => 3, 'changed' => 2, 'unchanged' => 1, 'applied' => 6, 'failed' => 1]], array_map(static fn (AuditChange $change): ?array => $change->summary, $audit->changes));
    }

    private static function job(bool $approved): ImportJob
    {
        $at = new \DateTimeImmutable('2026-12-16T10:00:00Z');

        return new ImportJob(
            self::ID, 'products', 'f05dcc92-3f9f-41ba-a905-5325ece4a239', 'admin', 'produkty.csv', 2048, ImportStatus::Cancelled, $at, $at, null, 40,
            10, 1, 3, 2, 1, 6, 1, false, $approved ? 'admin' : null, $approved ? $at : null, $at->modify('+7 days'),
        );
    }
}
