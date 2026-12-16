<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The approval of a validated job (I4) starts its execution, whose first batch commits with it; a second approval
 * finds the job running and is refused.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ApproveImportHandler
{
    public function __construct(
        private ImportJobs $jobs,
        private ClockInterface $clock,
        private ImportTypes $types,
        private AuditTrail $audit,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $jobBus,
    ) {
    }

    /**
     * @throws ImportNotFound
     * @throws ImportNotAwaitingApproval
     */
    public function __invoke(ApproveImport $command): void
    {
        if (!$this->jobs->approve($command->id, $command->staffId, $command->staffName, $this->clock->now())) {
            throw null === $this->jobs->find($command->id) ? new ImportNotFound() : new ImportNotAwaitingApproval();
        }
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        $this->audit->record(TransferAudit::ofImport($this->types, $job->type, AuditChange::action(TransferAudit::import(), $job->id, $job->fileName, TransferAudit::APPROVED)));
        $this->jobBus->dispatch(new ImportBatch($command->id, ImportPhase::Execution->value, 0));
    }
}
