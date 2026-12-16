<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Backoffice\Application\Audit\AuditEntryNotFound;
use App\Backoffice\Application\Audit\AuditEntryView;
use App\Backoffice\Application\Audit\GetAuditEntry;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetAuditEntryHandler
{
    public function __construct(private DbalAuditEntries $entries)
    {
    }

    /**
     * @throws AuditEntryNotFound
     */
    public function __invoke(GetAuditEntry $query): AuditEntryView
    {
        return $this->entries->find($query->id) ?? throw new AuditEntryNotFound();
    }
}
