<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Backoffice\Application\Export\ExportJobs;
use App\Backoffice\Application\Export\TransferAuditEntry;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Marks the job (I15). A pending job has its upload aborted here and a job awaiting the approval its working tables
 * removed, since no batch of theirs runs; a validating or running job is cleaned up by its batch, which stops before
 * its next unit. The applied units stay, and the audit entry of an approved job has their counts.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CancelImportHandler
{
    public const string AUDIT = 'upload_cancelled';

    public function __construct(private ImportJobs $jobs, private ImportFiles $files, private ExportJobs $audit, private ClockInterface $clock, private ImportTypes $types, private AuditTrail $trail)
    {
    }

    /**
     * @throws ImportNotFound
     * @throws ImportNotCancellable
     */
    public function __invoke(CancelImport $command): void
    {
        $uploadId = $this->jobs->uploadOf($command->id);
        $was = $this->jobs->cancel($command->id, $this->clock->now());
        if (null === $was) {
            throw null === $this->jobs->find($command->id) ? new ImportNotFound() : new ImportNotCancellable();
        }
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        // The counts are read under the lock of the job's row, which every applied unit takes too (I11).
        $this->trail->record(TransferAudit::executed($job, TransferAudit::ofImport($this->types, $job->type, AuditChange::action(TransferAudit::import(), $job->id, $job->fileName, TransferAudit::CANCELLED, ['status' => $was->value]))));
        if (ImportStatus::Pending === $was) {
            $this->audit->audit(new TransferAuditEntry($command->id, self::AUDIT, $command->staffId, $command->staffName, $this->clock->now(), $command->clientIp));
            if (null !== $uploadId) {
                $this->files->discard($command->id, $uploadId);
            }
        }
        if (ImportStatus::AwaitingApproval === $was) {
            $this->jobs->clearWork($command->id);
        }
    }
}
