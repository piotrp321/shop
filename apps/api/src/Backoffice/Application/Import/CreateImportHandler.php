<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Backoffice\Application\Export\ExportJobs;
use App\Backoffice\Application\Export\TransferAuditEntry;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * In the transaction of command.bus: the limit of active jobs of the staff member (W2, under a lock of the staff member,
 * so two concurrent creations count each other), the upload of the source in Garage (I1) and the job. An upload left by
 * a failed transaction belongs to no job and the purge aborts it (R2).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateImportHandler
{
    public const string AUDIT = 'upload';

    public function __construct(
        private ImportJobs $jobs,
        private ImportFiles $files,
        private ExportJobs $audit,
        private ClockInterface $clock,
        private ImportTypes $types,
        private AuditTrail $trail,
        #[Autowire(param: 'app.imports.max_active')] private int $maxActive,
        #[Autowire(param: 'app.imports.max_bytes')] private int $maxBytes,
    ) {
    }

    /**
     * @throws ImportFileTooLarge
     * @throws TooManyActiveImports
     */
    public function __invoke(CreateImport $command): void
    {
        if ($command->size > $this->maxBytes) {
            throw new ImportFileTooLarge($this->maxBytes);
        }
        $this->jobs->lockStaff($command->staffId);
        if ($this->jobs->activeCount($command->staffId) >= $this->maxActive) {
            throw new TooManyActiveImports($this->maxActive);
        }

        $now = $this->clock->now();
        $uploadId = $this->files->createUpload($command->id, $command->fileName);
        $this->jobs->create($command->id, $command->type, $command->staffId, $command->staffName, $command->fileName, $command->size, $uploadId, $now, $now->modify('+1 year'));
        $this->audit->audit(new TransferAuditEntry($command->id, self::AUDIT, $command->staffId, $command->staffName, $now, $command->clientIp));
        $this->trail->record(TransferAudit::ofImport($this->types, $command->type, AuditChange::created(TransferAudit::import(), $command->id, $command->fileName, ['type' => $command->type, 'fileName' => $command->fileName, 'size' => $command->size])));
    }
}
