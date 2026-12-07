<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Export\ExportJobs;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetImportHandler
{
    public function __construct(private ImportJobs $jobs, private ExportJobs $audit)
    {
    }

    public function __invoke(GetImport $query): ?ImportDetails
    {
        $job = $this->jobs->find($query->id);

        return null === $job ? null : new ImportDetails($job, $this->audit->auditOf($job->id));
    }
}
