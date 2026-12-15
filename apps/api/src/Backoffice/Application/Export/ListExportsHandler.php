<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListExportsHandler
{
    public function __construct(private ExportJobs $jobs)
    {
    }

    /**
     * @throws InvalidExportListCursor
     */
    public function __invoke(ListExports $query): ExportList
    {
        if ([] === $query->types) {
            return new ExportList([], null);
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

        return new ExportList($jobs, $next);
    }
}
