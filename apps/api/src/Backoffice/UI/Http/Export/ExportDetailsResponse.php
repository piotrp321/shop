<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportDetails;
use App\Backoffice\Application\Export\TransferAuditEntry;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A CSV export job with the downloads of its file.', required: ['export', 'downloads'])]
final readonly class ExportDetailsResponse
{
    /**
     * @param list<TransferDownloadResponse>|null $downloads
     */
    public function __construct(
        #[OA\Property(ref: new Model(type: ExportResponse::class))]
        public ExportResponse $export,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: TransferDownloadResponse::class)), nullable: true, description: 'Who downloaded the file and when, the oldest first; only with `system.transfers.view_all`, `null` otherwise.')]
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
