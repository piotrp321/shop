<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

final readonly class TransferDownloadResponse
{
    public function __construct(
        public string $staffName,
        public string $at,
        public ?string $clientIp,
    ) {
    }
}
