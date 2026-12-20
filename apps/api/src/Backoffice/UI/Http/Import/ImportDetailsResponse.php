<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Export\TransferAuditEntry;
use App\Backoffice\Application\Import\ImportDetails;

final readonly class ImportDetailsResponse
{
    /**
     * @param list<ImportAuditResponse>|null $audit
     */
    public function __construct(
        public ImportResponse $import,
        public ?array $audit,
    ) {
    }

    public static function of(ImportDetails $details, bool $canManage, bool $withAudit): self
    {
        return new self(
            ImportResponse::of($details->job, $canManage),
            !$withAudit ? null : array_map(static fn (TransferAuditEntry $entry): ImportAuditResponse => new ImportAuditResponse($entry->file, $entry->staffName, $entry->at->format(\DATE_ATOM), $entry->clientIp), $details->audit),
        );
    }
}
