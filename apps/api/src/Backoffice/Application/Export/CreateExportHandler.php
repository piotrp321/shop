<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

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
        $this->jobs->create(
            $command->id,
            $command->type,
            $command->staffId,
            $command->staffName,
            $filters,
            $labels,
            \sprintf('%s-%s.csv', $this->types->fileName($command->type), $now->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d-Hi')),
            $now,
            $now->modify('+1 year'),
        );
        $this->jobBus->dispatch(new ExportBatch($command->id, 0));
    }
}
