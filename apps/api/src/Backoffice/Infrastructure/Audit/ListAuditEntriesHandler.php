<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Backoffice\Application\Audit\AuditEntryCursor;
use App\Backoffice\Application\Audit\AuditEntryPage;
use App\Backoffice\Application\Audit\InvalidAuditEntryCursor;
use App\Backoffice\Application\Audit\ListAuditEntries;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListAuditEntriesHandler
{
    public function __construct(private DbalAuditEntries $entries)
    {
    }

    /**
     * @throws InvalidAuditEntryCursor
     */
    public function __invoke(ListAuditEntries $query): AuditEntryPage
    {
        $after = null === $query->after ? null : AuditEntryCursor::decode($query->after);
        $items = $this->entries->read($query->filter, $after, null, $query->perPage + 1);
        $hasNext = \count($items) > $query->perPage;
        $items = \array_slice($items, 0, $query->perPage);
        $last = array_last($items);

        $total = null;
        if (null === $after) {
            $total = $hasNext ? $this->entries->count($query->filter) : new BoundedCount(\count($items), false);
        }

        return new AuditEntryPage($items, $hasNext && null !== $last ? AuditEntryCursor::after($last)->encode() : null, $total);
    }
}
