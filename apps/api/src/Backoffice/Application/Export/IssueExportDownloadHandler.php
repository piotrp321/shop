<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class IssueExportDownloadHandler
{
    public const string FILE = 'export';

    public function __construct(private ExportJobs $jobs, private ExportFiles $files, private ClockInterface $clock)
    {
    }

    /**
     * @throws ExportNotFound
     * @throws ExportFileNotReady
     */
    public function __invoke(IssueExportDownload $command): string
    {
        $job = $this->jobs->find($command->id) ?? throw new ExportNotFound();
        if (ExportStatus::Completed !== $job->status) {
            throw new ExportFileNotReady();
        }

        $this->jobs->audit(new TransferAuditEntry($job->id, self::FILE, $command->staffId, $command->staffName, $this->clock->now(), $command->clientIp));

        return $this->files->downloadUrl($job->id);
    }
}
