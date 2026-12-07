<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The file first, then the row in the same transaction: a failure to remove the file rolls the removal back, so a job
 * never disappears with its file left behind.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeleteExportHandler
{
    public function __construct(private ExportJobs $jobs, private ExportFiles $files)
    {
    }

    /**
     * @throws ExportNotFound
     * @throws ExportStillActive
     */
    public function __invoke(DeleteExport $command): void
    {
        $job = $this->jobs->find($command->id) ?? throw new ExportNotFound();
        if ($job->status->isActive()) {
            throw new ExportStillActive();
        }

        $this->files->discard($job->id, $this->jobs->uploadOf($job->id));
        $this->jobs->delete($job->id);
    }
}
