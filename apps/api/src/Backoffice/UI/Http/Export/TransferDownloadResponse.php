<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A download of the file of a transfer.', required: ['staffName', 'at', 'clientIp'])]
final readonly class TransferDownloadResponse
{
    public function __construct(
        public string $staffName,
        #[OA\Property(format: 'date-time')]
        public string $at,
        #[OA\Property(description: 'The address the download was requested from.', nullable: true)]
        public ?string $clientIp,
    ) {
    }
}
