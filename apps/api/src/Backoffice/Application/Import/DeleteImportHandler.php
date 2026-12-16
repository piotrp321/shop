<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The files first, then the rows in the same transaction (R3): a failure to remove a file rolls the removal back. The
 * status is read under the lock of the job's row, so an approval that starts the job meanwhile is not lost.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteImportHandler
{
    public function __construct(private ImportJobs $jobs, private ImportFiles $files, private ImportTypes $types, private AuditTrail $audit)
    {
    }

    /**
     * @throws ImportNotFound
     * @throws ImportStillActive
     */
    public function __invoke(DeleteImport $command): void
    {
        $status = $this->jobs->lockStatus($command->id) ?? throw new ImportNotFound();
        if ($status->isActive()) {
            throw new ImportStillActive();
        }
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        $this->files->discard($command->id, $this->jobs->uploadOf($command->id));
        $this->jobs->delete($command->id);
        $this->audit->record(TransferAudit::ofImport($this->types, $job->type, AuditChange::deleted(TransferAudit::import(), $job->id, $job->fileName, ['type' => $job->type, 'fileName' => $job->fileName, 'size' => $job->size, 'status' => $job->status->value])));
    }
}
