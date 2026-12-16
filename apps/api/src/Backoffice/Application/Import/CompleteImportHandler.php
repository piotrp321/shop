<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Backoffice\Application\Export\ExportJobs;
use App\Backoffice\Application\Export\TransferAuditEntry;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * In the transaction of command.bus, under the lock of the pending job (so it completes once): completes the upload,
 * compares the size of the source with the declared one and reads its header synchronously (I1). A refused file is
 * removed and its job fails with the reason, which the handler returns instead of throwing, so the failure commits;
 * an accepted one starts the validation, whose first batch commits with it.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CompleteImportHandler
{
    public const string AUDIT = 'upload_completed';
    private const string SIZE_DIFFERS = 'Wysłany plik ma inny rozmiar niż wybrany. Wyślij go jeszcze raz.';

    public function __construct(
        private ImportJobs $jobs,
        private ImportFiles $files,
        private ImportTypes $types,
        private ExportJobs $audit,
        private ClockInterface $clock,
        private AuditTrail $trail,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $jobBus,
        #[Autowire(param: 'app.imports.header_bytes')] private int $headerBytes,
    ) {
    }

    /**
     * @return string|null the Polish reason the file was refused, null when its validation started
     *
     * @throws ImportNotFound
     * @throws ImportNotPending
     * @throws ImportUploadIncomplete
     */
    public function __invoke(CompleteImport $command): ?string
    {
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        $uploadId = $this->jobs->lockPending($job->id) ?? throw new ImportNotPending();

        $this->files->complete($job->id, $uploadId, $command->parts);
        $this->audit->audit(new TransferAuditEntry($job->id, self::AUDIT, $command->staffId, $command->staffName, $this->clock->now(), $command->clientIp));
        $this->trail->record(TransferAudit::ofImport($this->types, $job->type, AuditChange::action(TransferAudit::import(), $job->id, $job->fileName, TransferAudit::UPLOADED)));

        $size = $this->files->size($job->id);
        if ($size !== $job->size) {
            return $this->refuse($job->id, self::SIZE_DIFFERS);
        }
        $start = $this->files->read($job->id, 0, $this->headerBytes);
        try {
            $header = $this->types->header($job->type, $start, $size <= $this->headerBytes);
        } catch (InvalidImportFile $invalid) {
            return $this->refuse($job->id, $invalid->getMessage());
        } finally {
            fclose($start);
        }

        $this->jobs->startValidation($job->id, $header, $this->types->dataOffset($header));
        $this->jobBus->dispatch(new ImportBatch($job->id, ImportPhase::Validation->value, 0));

        return null;
    }

    private function refuse(string $id, string $reason): string
    {
        $this->files->discard($id, null);
        $this->jobs->refuse($id, $reason);

        return $reason;
    }
}
