<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The files first, then the rows in the same transaction (R3): a failure to remove a file rolls the removal back. The
 * status is read under the lock of the job's row, so an approval that starts the job meanwhile is not lost.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteImportHandler
{
    public function __construct(private ImportJobs $jobs, private ImportFiles $files)
    {
    }

    /**
     * @throws ImportNotFound
     * @throws ImportStillActive
     */
    public function __invoke(DeleteImport $command): void
    {
        $status = $this->jobs->lockStatus($command->id) ?? throw new ImportNotFound();
        if ($status->isActive()) {
            throw new ImportStillActive();
        }
        $this->files->discard($command->id, $this->jobs->uploadOf($command->id));
        $this->jobs->delete($command->id);
    }
}
