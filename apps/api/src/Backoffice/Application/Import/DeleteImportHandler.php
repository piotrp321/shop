<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The files first, then the rows in the same transaction (R3): a failure to remove a file rolls the removal back.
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
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        if ($job->status->isActive()) {
            throw new ImportStillActive();
        }
        $this->files->discard($job->id, $this->jobs->uploadOf($job->id));
        $this->jobs->delete($job->id);
    }
}
