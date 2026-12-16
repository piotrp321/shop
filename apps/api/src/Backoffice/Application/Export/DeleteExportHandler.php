<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The row and its audit entry first, then the file, all in the transaction of command.bus: a failure to remove the
 * file rolls the removal and the entry back, so a job never disappears with its file left behind, and a failure of the
 * entry stops before the file, which cannot be brought back.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteExportHandler
{
    public function __construct(private ExportJobs $jobs, private ExportFiles $files, private ExportTypes $types, private AuditTrail $audit)
    {
    }

    /**
     * @throws ExportNotFound
     * @throws ExportStillActive
     */
    public function __invoke(DeleteExport $command): void
    {
        $job = $this->jobs->find($command->id) ?? throw new ExportNotFound();
        if ($job->status->isActive()) {
            throw new ExportStillActive();
        }

        $uploadId = $this->jobs->uploadOf($job->id);
        $this->jobs->delete($job->id);
        $this->audit->record(TransferAudit::ofExport($this->types, $job->type, AuditChange::deleted(TransferAudit::export(), $job->id, $job->fileName, TransferAudit::exportFields($job->type, $job->filters, $job->fileName))));
        $this->files->discard($job->id, $uploadId);
    }
}
