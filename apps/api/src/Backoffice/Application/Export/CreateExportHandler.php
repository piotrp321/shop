<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * In the transaction of command.bus: checks the filters with the grid's rules, the limit of active jobs of the staff
 * member (W2, under a lock of the staff member, so two concurrent creations count each other) and the room of the files
 * (R5), records the job and sends its first batch, so the job and its message commit together.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateExportHandler
{
    private const string TIME_ZONE = 'Europe/Warsaw';

    public function __construct(
        private ExportJobs $jobs,
        private ExportTypes $types,
        private ClockInterface $clock,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $jobBus,
        #[Autowire(param: 'app.exports.max_active')] private int $maxActive,
        #[Autowire(param: 'app.exports.storage_limit')] private int $storageLimit,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws InvalidExportFilters
     * @throws ExportFilterNotFound
     * @throws TooManyActiveExports
     * @throws ExportStorageFull
     */
    public function __invoke(CreateExport $command): void
    {
        $labels = $this->types->check($command->type, $command->filters);

        $this->jobs->lockStaff($command->staffId);
        if ($this->jobs->activeCount($command->staffId) >= $this->maxActive) {
            throw new TooManyActiveExports($this->maxActive);
        }
        if ($this->jobs->storageUsed() >= $this->storageLimit) {
            throw new ExportStorageFull();
        }

        $now = $this->clock->now();
        /** @var array<string, string> $filters the check accepted only texts */
        $filters = $command->filters;
        $fileName = \sprintf('%s-%s.csv', $this->types->fileName($command->type), $now->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d-Hi'));
        $this->jobs->create(
            $command->id,
            $command->type,
            $command->staffId,
            $command->staffName,
            $filters,
            $labels,
            $fileName,
            $now,
            $now->modify($this->types->retention($command->type)),
        );
        $this->audit->record(TransferAudit::ofExport($this->types, $command->type, AuditChange::created(TransferAudit::export(), $command->id, $fileName, TransferAudit::exportFields($command->type, $filters, $fileName))));
        $this->jobBus->dispatch(new ExportBatch($command->id, 0));
    }
}
