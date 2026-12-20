<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportDetails;
use App\Backoffice\Application\Export\TransferAuditEntry;

final readonly class ExportDetailsResponse
{
    /**
     * @param list<TransferDownloadResponse>|null $downloads
     */
    public function __construct(
        public ExportResponse $export,
        public ?array $downloads,
    ) {
    }

    public static function of(ExportDetails $details, bool $canManage, bool $withAudit): self
    {
        return new self(
            ExportResponse::of($details->job, $canManage),
            !$withAudit ? null : array_map(static fn (TransferAuditEntry $entry): TransferDownloadResponse => new TransferDownloadResponse($entry->staffName, $entry->at->format(\DATE_ATOM), $entry->clientIp), $details->audit),
        );
    }
}
