<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

final readonly class ImportReportResponse
{
    public function __construct(
        public string $url,
    ) {
    }
}
