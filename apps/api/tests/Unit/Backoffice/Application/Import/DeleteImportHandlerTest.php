<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application\Import;

use App\Backoffice\Application\Import\DeleteImport;
use App\Backoffice\Application\Import\DeleteImportHandler;
use App\Backoffice\Application\Import\ImportFiles;
use App\Backoffice\Application\Import\ImportJobs;
use App\Backoffice\Application\Import\ImportStatus;
use App\Backoffice\Application\Import\ImportStillActive;
use App\Backoffice\Application\Import\ImportTypes;
use App\Tests\Support\Audit\RecordingAuditTrail;
use PHPUnit\Framework\TestCase;

/**
 * A job awaiting the approval is not active, but an approval may start it between a read and the removal: the
 * removal decides on the status read under the lock of the job's row (docs/features/csv-transfer/spec.md, R3, I15).
 */
final class DeleteImportHandlerTest extends TestCase
{
    public function testAJobApprovedBeforeTheLockIsNotRemoved(): void
    {
        $jobs = $this->createMock(ImportJobs::class);
        $jobs->method('lockStatus')->willReturn(ImportStatus::Running);
        $jobs->expects(self::never())->method('delete');
        $files = $this->createMock(ImportFiles::class);
        $files->expects(self::never())->method('discard');

        $this->expectException(ImportStillActive::class);
        new DeleteImportHandler($jobs, $files, $this->createStub(ImportTypes::class), new RecordingAuditTrail())(new DeleteImport('0193a1a0-0000-7000-8000-000000000001'));
    }
}
