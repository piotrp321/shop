<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

use App\Backoffice\Application\Export\ExportBatch;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportSource;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One batch of an export job (E7), on indexing.bus, which has no transaction: the batch waits on the index, the
 * database and Garage for up to a part of the file, so it holds a lease of the job instead of a lock. (1) The claim in a
 * short transaction; (2) outside it the pages of the source up to the size of a part, the lease renewed after each,
 * and the part sent under the number of the batch; (3) the position and the next batch in a short transaction, only
 * while the lease is held, or the completion of the file. A lost lease stops the batch without an effect; a job
 * cancelled meanwhile is cleaned up by the batch that sees it; a file that would exceed the room of all files (R5)
 * fails its job, and the batch aborts its upload or deletes the completed object.
 */
#[AsMessageHandler(bus: 'indexing.bus')]
final readonly class ExportBatchHandler
{
    public const string STORAGE_FULL = 'Brak miejsca na pliki eksportów: ten plik przekroczyłby limit. Usuń stare eksporty albo zawęź filtry i uruchom eksport ponownie.';

    public function __construct(
        private DbalExportJobs $jobs,
        private ModuleExportTypes $types,
        private GarageExportFiles $files,
        private Connection $connection,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $bus,
        #[Autowire(param: 'app.exports.lease_seconds')] private int $leaseSeconds,
        #[Autowire(param: 'app.exports.page_size')] private int $pageSize,
        #[Autowire(param: 'app.exports.part_bytes')] private int $partBytes,
    ) {
    }

    public function __invoke(ExportBatch $message): void
    {
        $id = $message->exportId;
        $claim = $this->jobs->claim($id, $message->batch, $this->leaseSeconds);
        if (null === $claim) {
            return;
        }
        if ($claim->cancelled) {
            $this->cleanUp($id, $this->types->source($claim->type), $claim->uploadId, $claim->cursor);

            return;
        }

        // Every failure after the claim gives the lease back, or the retries would find it held and drop the batch.
        try {
            $this->run($id, $message->batch, $claim, $this->types->source($claim->type));
        } catch (\Throwable $exception) {
            $this->jobs->release($id, $claim->token);

            throw $exception;
        }
    }

    /**
     * @param ExportSource<object> $source
     */
    private function run(string $id, int $batch, ExportClaim $claim, ExportSource $source): void
    {
        $uploadId = $claim->uploadId;
        if (null === $uploadId) {
            $uploadId = $this->files->createUpload($id, $claim->fileName);
            if (LeaseState::Held !== $state = $this->jobs->recordUpload($id, $claim->token, $uploadId)) {
                $this->files->abort($id, $uploadId);
                if (LeaseState::Cancelled === $state) {
                    $this->cleanUp($id, $source, null, $claim->cursor);
                }

                return;
            }
        }

        $filters = $this->types->stored($source, $claim->filters);
        $buffer = fopen('php://temp', 'w+');
        \assert(false !== $buffer);
        try {
            if (0 === $batch) {
                fwrite($buffer, CsvFormat::BOM);
                CsvFormat::writeRow($buffer, $source->header());
            }
            $cursor = $claim->cursor;
            $rows = 0;
            do {
                \assert($this->pageSize > 0);
                $page = $source->page($filters, $cursor, $claim->startedAt, $this->pageSize);
                foreach ($page->rows as $row) {
                    CsvFormat::writeRow($buffer, $row);
                    ++$rows;
                }
                $cursor = $page->cursor;
                $state = $this->jobs->renew($id, $claim->token, $this->leaseSeconds);
                if (LeaseState::Held !== $state) {
                    if (LeaseState::Cancelled === $state) {
                        $this->cleanUp($id, $source, $uploadId, $cursor);
                    }

                    return;
                }
            } while (!$page->ended && ftell($buffer) < $this->partBytes);

            $bytes = (int) ftell($buffer);
            $parts = $claim->parts;
            if ($bytes > 0) {
                rewind($buffer);
                $parts[(string) ($batch + 1)] = $this->files->uploadPart($id, $uploadId, $batch + 1, $buffer);
            }
        } finally {
            fclose($buffer);
        }

        $totalRows = $claim->rows + $rows;
        $size = $claim->size + $bytes;
        if ($page->ended) {
            // Completing the upload cannot be undone: only the copy that still holds the lease does it.
            $state = $this->jobs->renew($id, $claim->token, $this->leaseSeconds);
            if (LeaseState::Held !== $state) {
                if (LeaseState::Cancelled === $state) {
                    $this->cleanUp($id, $source, $uploadId, $cursor);
                }

                return;
            }
            $this->files->complete($id, $uploadId, $parts);
            $state = $this->jobs->complete($id, $claim->token, $parts, $totalRows, $size);
            if (LeaseState::StorageFull === $state) {
                $this->jobs->fail($id, self::STORAGE_FULL);
            }
            $source->close($cursor);
            if (LeaseState::Cancelled === $state || LeaseState::StorageFull === $state) {
                // Cancelled between the last page and the completion, or beyond the room: the file is complete but nobody gets it.
                $this->files->discard($id, null);
                $this->jobs->cleanedUp($id);
            }

            return;
        }

        $state = $this->connection->transactional(function () use ($id, $claim, $cursor, $parts, $totalRows, $size, $batch): LeaseState {
            $state = $this->jobs->advance($id, $claim->token, $cursor, $parts, $totalRows, $size, $batch + 1);
            if (LeaseState::Held === $state) {
                $this->bus->dispatch(new ExportBatch($id, $batch + 1));
            }

            return $state;
        });
        if (LeaseState::StorageFull === $state) {
            $this->jobs->fail($id, self::STORAGE_FULL);
        }
        if (LeaseState::Cancelled === $state || LeaseState::StorageFull === $state) {
            $this->cleanUp($id, $source, $uploadId, $cursor);
        }
    }

    /**
     * @param ExportSource<object>      $source
     * @param array<string, mixed>|null $cursor
     */
    private function cleanUp(string $id, ExportSource $source, ?string $uploadId, ?array $cursor): void
    {
        if (null !== $uploadId) {
            $this->files->discard($id, $uploadId);
        }
        if (null !== $cursor) {
            $source->close($cursor);
        }
        $this->jobs->cleanedUp($id);
    }
}
