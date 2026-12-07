<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

use App\Backoffice\Application\Export\ExportBatch;
use App\Shared\Infrastructure\Export\ExportSnapshotLost;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;

/**
 * A batch whose message used up its retries (or failed for good) ends its job as failed with a Polish message (E9):
 * the upload is aborted and the snapshot of the source closed, so nothing waits for the purge. The message itself
 * goes on to `failed` as every message does.
 */
final readonly class FailExportOnLastAttempt
{
    public const string FAILED = 'Eksport nie powiódł się. Uruchom go ponownie.';

    public function __construct(
        private DbalExportJobs $jobs,
        private ModuleExportTypes $types,
        private GarageExportFiles $files,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(priority: -50)]
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ExportBatch || $event->willRetry()) {
            return;
        }

        $held = $this->jobs->fail($message->exportId, self::snapshotLost($event->getThrowable()) ? ExportSnapshotLost::POLISH : self::FAILED);
        if (null === $held) {
            return;
        }
        try {
            if (null !== $held['uploadId']) {
                $this->files->discard($message->exportId, $held['uploadId']);
            }
            if ([] !== $held['cursor']) {
                $this->types->source($held['type'])->close($held['cursor']);
            }
        } catch (\Throwable $exception) {
            // The purge aborts an upload that no active job holds.
            $this->logger->warning('The clean-up of the failed export {export} failed.', ['export' => $message->exportId, 'exception' => $exception]);
        }
    }

    private static function snapshotLost(\Throwable $throwable): bool
    {
        for ($current = $throwable; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ExportSnapshotLost) {
                return true;
            }
            if ($current instanceof WrappedExceptionsInterface && [] !== $current->getWrappedExceptions(ExportSnapshotLost::class, true)) {
                return true;
            }
        }

        return false;
    }
}
