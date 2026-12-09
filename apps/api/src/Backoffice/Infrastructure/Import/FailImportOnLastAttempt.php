<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

use App\Backoffice\Application\Import\ImportBatch;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * A batch whose message used up its retries (or failed for good) ends its job as failed with a Polish message: the
 * working tables and the source are removed, so nothing waits for the purge. The units applied before stay applied
 * (I15). The message itself goes on to `failed` as every message does.
 */
final readonly class FailImportOnLastAttempt
{
    public const string FAILED = 'Import nie powiódł się. Wiersze zastosowane wcześniej zostają. Sprawdź dane i wyślij plik ponownie.';

    public function __construct(
        private DbalImportJobs $jobs,
        private GarageImportFiles $files,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(priority: -50)]
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ImportBatch || $event->willRetry()) {
            return;
        }
        if (!$this->jobs->fail($message->importId, self::FAILED)) {
            return;
        }
        try {
            $this->files->discard($message->importId, null);
        } catch (\Throwable $exception) {
            // The purge removes the files of a job when it expires.
            $this->logger->warning('The clean-up of the failed import {import} failed.', ['import' => $message->importId, 'exception' => $exception]);
        }
    }
}
