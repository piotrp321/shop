<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Audit\TransferAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Backoffice\Application\Export\ExportJobs;
use App\Backoffice\Application\Export\TransferAuditEntry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The address of the report of errors (I13), recorded in the audit like the download of an export (S5).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class IssueImportReportDownloadHandler
{
    public const string AUDIT = 'errors';

    public function __construct(private ImportJobs $jobs, private ImportFiles $files, private ExportJobs $audit, private ClockInterface $clock, private ImportTypes $types, private AuditTrail $trail)
    {
    }

    /**
     * @throws ImportNotFound
     * @throws ImportReportNotReady
     */
    public function __invoke(IssueImportReportDownload $command): string
    {
        $job = $this->jobs->find($command->id) ?? throw new ImportNotFound();
        if (!$job->hasReport) {
            throw new ImportReportNotReady();
        }
        $this->audit->audit(new TransferAuditEntry($job->id, self::AUDIT, $command->staffId, $command->staffName, $this->clock->now(), $command->clientIp));
        $this->trail->record(TransferAudit::ofImport($this->types, $job->type, AuditChange::action(TransferAudit::import(), $job->id, $job->fileName, TransferAudit::DOWNLOADED, null, ['file' => self::AUDIT])));

        return $this->files->reportUrl($job->id);
    }
}
