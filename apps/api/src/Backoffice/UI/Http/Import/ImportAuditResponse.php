<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'An operation on the files of an import.', required: ['kind', 'staffName', 'at', 'clientIp'])]
final readonly class ImportAuditResponse
{
    public function __construct(
        #[OA\Property(description: 'The upload started, completed or cancelled, or the report of errors downloaded.', enum: ['upload', 'upload_completed', 'upload_cancelled', 'errors'])]
        public string $kind,
        public string $staffName,
        #[OA\Property(format: 'date-time')]
        public string $at,
        #[OA\Property(description: 'The address the request came from.', nullable: true)]
        public ?string $clientIp,
    ) {
    }
}
