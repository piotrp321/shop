<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Export\ExportListCursor;
use App\Backoffice\Application\Export\InvalidExportListCursor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListImportsHandler
{
    public function __construct(private ImportJobs $jobs)
    {
    }

    /**
     * @throws InvalidExportListCursor
     */
    public function __invoke(ListImports $query): ImportList
    {
        if ([] === $query->types) {
            return new ImportList([], null);
        }
        $after = null === $query->after ? null : ExportListCursor::decode($query->after);
        // One more than the page tells whether there is a next one.
        $jobs = $this->jobs->page($query->staffId, $query->types, $query->status, $after, $query->perPage + 1);
        $next = null;
        if (\count($jobs) > $query->perPage) {
            $jobs = \array_slice($jobs, 0, $query->perPage);
            $last = $jobs[$query->perPage - 1];
            $next = new ExportListCursor($last->createdAt, $last->id)->encode();
        }

        return new ImportList($jobs, $next);
    }
}
