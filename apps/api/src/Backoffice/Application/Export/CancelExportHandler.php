<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only marks the job: its next batch, or the batch in progress at its next page, sees the status, aborts the upload and
 * closes the snapshot (E7, E9). The cancellation waits at most for the short claim or result transaction of a batch.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CancelExportHandler
{
    public function __construct(private ExportJobs $jobs, private ClockInterface $clock, private ExportTypes $types, private AuditTrail $audit)
    {
    }

    /**
     * @throws ExportNotFound
     * @throws ExportNotActive
     */
    public function __invoke(CancelExport $command): void
    {
        if ($this->jobs->cancel($command->id, $this->clock->now())) {
            $job = $this->jobs->find($command->id) ?? throw new ExportNotFound();
            $this->audit->record(TransferAudit::ofExport($this->types, $job->type, AuditChange::action(TransferAudit::export(), $job->id, $job->fileName, TransferAudit::CANCELLED)));

            return;
        }

        throw null === $this->jobs->find($command->id) ? new ExportNotFound() : new ExportNotActive();
    }
}
