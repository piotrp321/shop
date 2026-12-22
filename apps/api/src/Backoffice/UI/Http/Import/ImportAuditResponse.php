<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

final readonly class ImportAuditResponse
{
    public function __construct(
        public string $kind,
        public string $staffName,
        public string $at,
        public ?string $clientIp,
    ) {
    }
}
