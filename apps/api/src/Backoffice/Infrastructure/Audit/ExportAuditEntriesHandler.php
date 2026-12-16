<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Backoffice\Application\Audit\AuditEntryCursor;
use App\Backoffice\Application\Audit\AuditEntryExportPage;
use App\Backoffice\Application\Audit\ExportAuditEntries;
use App\Backoffice\Application\Audit\InvalidAuditEntryCursor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportAuditEntriesHandler
{
    public function __construct(private DbalAuditEntries $entries)
    {
    }

    /**
     * @throws InvalidAuditEntryCursor a cursor that is not of this export
     */
    public function __invoke(ExportAuditEntries $query): AuditEntryExportPage
    {
        $text = $query->cursor['after'] ?? null;
        $after = match (true) {
            null === $query->cursor || [] === $query->cursor => null,
            \is_string($text) => AuditEntryCursor::decode($text),
            default => throw new InvalidAuditEntryCursor(),
        };

        $entries = $this->entries->read($query->filter, $after, $query->startedAt, $query->limit + 1);
        $ended = \count($entries) <= $query->limit;
        $entries = \array_slice($entries, 0, $query->limit);
        $last = array_last($entries);
        $cursor = null === $last ? (null === $after ? [] : ['after' => $after->encode()]) : ['after' => AuditEntryCursor::after($last)->encode()];

        return new AuditEntryExportPage($entries, $cursor, $ended);
    }
}
