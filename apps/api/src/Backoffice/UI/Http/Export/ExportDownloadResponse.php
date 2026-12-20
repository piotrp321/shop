<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

final readonly class ExportDownloadResponse
{
    public function __construct(
        public string $url,
    ) {
    }
}
