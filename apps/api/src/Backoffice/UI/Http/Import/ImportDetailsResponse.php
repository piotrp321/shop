<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Export\TransferAuditEntry;
use App\Backoffice\Application\Import\ImportDetails;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A CSV import job with the operations on its files.', required: ['import', 'audit'])]
final readonly class ImportDetailsResponse
{
    /**
     * @param list<ImportAuditResponse>|null $audit
     */
    public function __construct(
        #[OA\Property(ref: new Model(type: ImportResponse::class))]
        public ImportResponse $import,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: ImportAuditResponse::class)), nullable: true, description: 'The operations on the files, the oldest first; only with `system.transfers.view_all`, `null` otherwise.')]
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
