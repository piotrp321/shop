<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetExportHandler
{
    public function __construct(private ExportJobs $jobs)
    {
    }

    public function __invoke(GetExport $query): ?ExportDetails
    {
        $job = $this->jobs->find($query->id);

        return null === $job ? null : new ExportDetails($job, $this->jobs->auditOf($job->id));
    }
}
