<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Backoffice\Application\Import\ImportBatch;
use App\Backoffice\Application\Import\ImportPhase;
use App\Backoffice\Application\Import\ImportStatus;
use App\Backoffice\Application\Port\MessagingStatistics;
use App\Backoffice\Infrastructure\Export\LeaseState;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Csv\CsvRecord;
use App\Shared\Infrastructure\Import\ImportApplier;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Shared\Infrastructure\Import\ImportUnitPostponed;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * One batch of an import job (I2, I3, I11), on indexing.bus, which has no transaction: the batch reads a range of the
 * source from Garage and checks or applies its units, so it holds a lease of the job instead of a lock.
 *
 * - The claim in a short transaction; a stale or doubled message ends there without an effect.
 * - The validation checks the whole units of the range in one call of the applier and, in one transaction under the
 *   lock of the job, records their keys (I12), errors and counts, the position and the next batch.
 * - The execution applies each unit in its own transaction (I11): the lock of the job, its row number, the command of
 *   the module and the position; a rejected unit is rolled back and its errors and position are written by a second
 *   transaction. A stale copy or a retry therefore starts from the first unit not applied. Before its range it waits
 *   while the queues of events are long (W3).
 * - After the last record of a phase, the next batch writes the report of errors (I13) and ends the phase.
 */
#[AsMessageHandler(bus: 'indexing.bus')]
final readonly class ImportBatchHandler
{
    public const int WAIT_MILLISECONDS = 60_000;
    private const string TOO_MANY_ROWS = 'Plik ma więcej niż %d wierszy danych. Podziel go na mniejsze pliki.';

    public function __construct(
        private DbalImportJobs $jobs,
        private ModuleImportTypes $types,
        private GarageImportFiles $files,
        private ImportReader $reader,
        private MessagingStatistics $messaging,
        private Connection $connection,
        private ManagerRegistry $doctrine,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $bus,
        #[Autowire(param: 'app.imports.lease_seconds')] private int $leaseSeconds,
        #[Autowire(param: 'app.imports.validation_units')] private int $validationUnits,
        #[Autowire(param: 'app.imports.execution_units')] private int $executionUnits,
        #[Autowire(param: 'app.imports.max_rows')] private int $maxRows,
        #[Autowire(param: 'app.imports.outbox_limit')] private int $outboxLimit,
        #[Autowire(param: 'app.imports.events_limit')] private int $eventsLimit,
    ) {
    }

    public function __invoke(ImportBatch $message): void
    {
        $id = $message->importId;
        $phase = ImportPhase::from($message->phase);
        $claim = $this->jobs->claim($id, $phase, $message->batch, $this->leaseSeconds);
        if (null === $claim) {
            return;
        }
        if ($claim->cancelled) {
            $this->jobs->clearWork($id);

            return;
        }

        try {
            if (ImportPhase::Validation === $phase) {
                $this->validate($id, $message->batch, $claim);
            } else {
                $this->execute($id, $message->batch, $claim);
            }
        } catch (ImportUnitTooLong $tooLong) {
            $this->failJob($id, $tooLong->getMessage());
        } catch (ImportUnitPostponed) {
            // As at congestion (W3): the units before this one are applied, the batch goes on from it later (I11).
            $this->jobs->release($id, $claim->token);
            $this->bus->dispatch(new ImportBatch($id, $phase->value, $message->batch), [new DelayStamp(self::WAIT_MILLISECONDS)]);
        } catch (\Throwable $exception) {
            $this->jobs->release($id, $claim->token);

            throw $exception;
        } finally {
            $this->forget();
        }
    }

    private function validate(string $id, int $batch, ImportClaim $claim): void
    {
        $applier = $this->types->applier($claim->type);
        $range = $this->reader->read($id, $applier, $claim->header, $claim->size, $claim->byteOffset, $claim->rowNumber, $this->validationUnits);
        if (null === $range) {
            $this->finish($id, $claim, ImportPhase::Validation);

            return;
        }

        $rows = $claim->rows + array_sum(array_map(\count(...), $range->units));
        if ($rows > $this->maxRows) {
            $this->failJob($id, \sprintf(self::TOO_MANY_ROWS, $this->maxRows));

            return;
        }

        $readable = [];
        foreach ($range->units as $index => $records) {
            if (null !== $unit = self::unit($records)) {
                $readable[$index] = $unit;
            }
        }
        $checks = array_combine(array_keys($readable), [] === $readable ? [] : $applier->check(array_values($readable)));

        $state = $this->connection->transactional(function () use ($id, $batch, $claim, $range, $applier, $readable, $checks): LeaseState {
            $state = $this->jobs->lockBatch($id, $claim->token, ImportStatus::Validating);
            if (LeaseState::Held !== $state) {
                return $state;
            }
            $errors = [];
            $counts = ['rows' => 0, 'invalid' => 0, 'created' => 0, 'changed' => 0, 'unchanged' => 0];
            foreach ($range->units as $index => $records) {
                $counts['rows'] += \count($records);
                $unit = $readable[$index] ?? null;
                if (null === $unit) {
                    $errors = [...$errors, ...self::recordErrors($records)];
                    $counts['invalid'] += \count($records);
                    continue;
                }
                [$keys, $unitErrors] = self::distinctKeys($applier->keys($unit));
                $unitErrors = [...$checks[$index]->errors, ...$unitErrors];
                $outcome = [] === $unitErrors ? $checks[$index]->outcome : null;
                $taken = $this->jobs->recordKeys($id, $keys, $unit->firstRow(), \count($records), $outcome);
                foreach ($keys as $key) {
                    if (isset($taken[$key->key])) {
                        $unitErrors[] = new ImportRowError($key->row, $key->column, DbalImportJobs::repetition($key->value, $key->column, $taken[$key->key]));
                    }
                }
                if ([] === $unitErrors) {
                    \assert(null !== $outcome);
                    ++$counts[$outcome->value];
                    continue;
                }
                if (null !== $outcome) {
                    $this->jobs->invalidateKeys($id, $keys, $unit->firstRow());
                }
                $errors = [...$errors, ...$unitErrors];
                $counts['invalid'] += \count($records);
            }
            $this->jobs->recordErrors($id, $errors);
            $this->jobs->advanceValidation($id, $claim->token, new ImportProgress(
                $range->byteOffset,
                $range->rowNumber,
                $counts['rows'],
                $counts['invalid'],
                $counts['created'],
                $counts['changed'],
                $counts['unchanged'],
            ), $batch + 1);
            if ($range->ended) {
                $this->jobs->reportRepetitions($id);
            }
            $this->bus->dispatch(new ImportBatch($id, ImportPhase::Validation->value, $batch + 1));

            return LeaseState::Held;
        });
        if (LeaseState::Cancelled === $state) {
            $this->jobs->clearWork($id);
        }
    }

    private function execute(string $id, int $batch, ImportClaim $claim): void
    {
        if ($this->congested()) {
            // No progress: the same batch comes back later and is claimed again (W3).
            $this->jobs->release($id, $claim->token);
            $this->bus->dispatch(new ImportBatch($id, ImportPhase::Execution->value, $batch), [new DelayStamp(self::WAIT_MILLISECONDS)]);

            return;
        }

        $applier = $this->types->applier($claim->type);
        $range = $this->reader->read($id, $applier, $claim->header, $claim->size, $claim->byteOffset, $claim->rowNumber, $this->executionUnits);
        if (null === $range) {
            $this->finish($id, $claim, ImportPhase::Execution);

            return;
        }

        $author = new ImportAuthor($claim->staffId, $claim->staffName, $id);
        $rowNumber = $claim->rowNumber;
        foreach ($range->units as $records) {
            $last = $records[\count($records) - 1];
            $state = $this->applyUnit($id, $claim, $applier, $author, $records, $rowNumber, $claim->byteOffset + $last->end);
            if (LeaseState::Held !== $state) {
                if (LeaseState::Cancelled === $state) {
                    $this->jobs->clearWork($id);
                }

                return;
            }
            $rowNumber = $last->number;
        }

        $state = $this->connection->transactional(function () use ($id, $batch, $claim, $range): LeaseState {
            $state = $this->jobs->advanceExecution($id, $claim->token, $range->byteOffset, $range->rowNumber, $batch + 1);
            if (LeaseState::Held === $state) {
                $this->bus->dispatch(new ImportBatch($id, ImportPhase::Execution->value, $batch + 1));
            }

            return $state;
        });
        if (LeaseState::Cancelled === $state) {
            $this->jobs->clearWork($id);
        }
    }

    /**
     * One unit of the execution in its own transaction (I11); a rejected unit leaves its errors in a second one.
     *
     * @param non-empty-list<CsvRecord> $records
     * @param int                       $byteOffset the byte of the source after the unit
     */
    private function applyUnit(string $id, ImportClaim $claim, ImportApplier $applier, ImportAuthor $author, array $records, int $rowBefore, int $byteOffset): LeaseState
    {
        $last = $records[\count($records) - 1];
        $unit = self::unit($records);
        $rows = \count($records);
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->connection->transactional(function () use ($id, $claim, $applier, $author, $records, $unit, $rows, $rowBefore, $byteOffset, $last): LeaseState {
                    $state = $this->jobs->lockUnit($id, $claim->token, $rowBefore);
                    if (LeaseState::Held !== $state) {
                        return $state;
                    }
                    if (null === $unit) {
                        throw new ImportUnitRejected(self::recordErrors($records));
                    }
                    $repeated = $this->jobs->repeated($id, $applier->keys($unit));
                    if ([] !== $repeated) {
                        // The report of the execution replaces the one of the validation (I13): its other errors stay.
                        throw new ImportUnitRejected([...$applier->check([$unit])[0]->errors, ...$repeated]);
                    }
                    $outcome = $applier->apply($unit, $author);
                    $this->jobs->advanceUnit($id, $byteOffset, $last->number, ImportOutcome::Unchanged === $outcome ? 0 : $rows, 0, $this->leaseSeconds, $outcome);

                    return LeaseState::Held;
                });
            } catch (ImportUnitRejected $rejected) {
                $this->forget();
                if ($rejected->retryable && 1 === $attempt) {
                    continue;
                }

                return $this->connection->transactional(function () use ($id, $claim, $rejected, $rows, $rowBefore, $byteOffset, $last): LeaseState {
                    $state = $this->jobs->lockUnit($id, $claim->token, $rowBefore);
                    if (LeaseState::Held === $state) {
                        $this->jobs->recordErrors($id, $rejected->errors);
                        $this->jobs->advanceUnit($id, $byteOffset, $last->number, 0, $rows, $this->leaseSeconds);
                    }

                    return $state;
                });
            } finally {
                $this->forget();
            }
        }
    }

    /**
     * The end of a phase (I3, I4, I13): the report of errors is written again from the start, so a retry after it only
     * writes it once more; then the job waits for the approval or ends.
     */
    private function finish(string $id, ImportClaim $claim, ImportPhase $phase): void
    {
        $hasReport = $this->jobs->hasErrors($id);
        if ($hasReport) {
            $report = fopen('php://temp', 'w+');
            \assert(false !== $report);
            try {
                fwrite($report, CsvFormat::BOM);
                CsvFormat::writeRow($report, ['wiersz', 'kolumna', 'przyczyna']);
                foreach ($this->jobs->errors($id) as $error) {
                    CsvFormat::writeRow($report, [$error->row, $error->column, $error->reason]);
                }
                rewind($report);
                $this->files->writeReport($id, $this->types->reportName($claim->type), $report);
            } finally {
                fclose($report);
            }
        }

        $state = ImportPhase::Validation === $phase
            ? $this->jobs->finishValidation($id, $claim->token, $hasReport)
            : $this->jobs->finishExecution($id, $claim->token, $hasReport);
        if (LeaseState::Cancelled === $state) {
            $this->jobs->clearWork($id);
        }
    }

    private function failJob(string $id, string $reason): void
    {
        if ($this->jobs->fail($id, $reason)) {
            $this->files->discard($id, null);
        }
    }

    /**
     * Whether the events of the shop wait too long already (W3): the outbox, or the queue `events` of the broker when
     * its management API answers.
     */
    private function congested(): bool
    {
        $outbox = $this->messaging->outboxPending();
        if ($outbox->capped || $outbox->value >= $this->outboxLimit) {
            return true;
        }
        foreach (($this->messaging->startQueues())() ?? [] as $queue) {
            if ('events' === $queue->name && $queue->messages >= $this->eventsLimit) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forgets what the ORM read for the previous unit, or replaces the entity manager when a failed write closed it.
     */
    private function forget(): void
    {
        $manager = $this->doctrine->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->doctrine->resetManager();

            return;
        }
        $manager->clear();
    }

    /**
     * @param non-empty-list<CsvRecord> $records
     */
    private static function unit(array $records): ?ImportUnit
    {
        $rows = [];
        foreach ($records as $record) {
            if (null === $record->cells) {
                return null;
            }
            $rows[$record->number] = $record->cells;
        }

        return new ImportUnit($rows);
    }

    /**
     * The errors of a unit with an unreadable record: the reason of each such record, and for the others that their
     * unit cannot be read.
     *
     * @param non-empty-list<CsvRecord> $records
     *
     * @return non-empty-list<ImportRowError>
     */
    private static function recordErrors(array $records): array
    {
        $errors = [];
        foreach ($records as $record) {
            if (null !== $record->error) {
                $errors[] = new ImportRowError($record->number, '', $record->error);
            }
        }
        \assert([] !== $errors);

        return $errors;
    }

    /**
     * The keys of a unit once each; a key the unit holds twice is an error of its second row.
     *
     * @param list<ImportKey> $keys
     *
     * @return array{list<ImportKey>, list<ImportRowError>}
     */
    private static function distinctKeys(array $keys): array
    {
        $distinct = [];
        $errors = [];
        foreach ($keys as $key) {
            if (isset($distinct[$key->key])) {
                $errors[] = new ImportRowError($key->row, $key->column, DbalImportJobs::repetition($key->value, $key->column, $distinct[$key->key]->row));
                continue;
            }
            $distinct[$key->key] = $key;
        }

        return [array_values($distinct), $errors];
    }
}
