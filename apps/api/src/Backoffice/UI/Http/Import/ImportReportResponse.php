<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A signed address of the report of errors of an import.', required: ['url'])]
final readonly class ImportReportResponse
{
    public function __construct(
        #[OA\Property(format: 'uri', description: 'A GET address of the report, valid for 60 seconds; it comes as an attachment with its name.')]
        public string $url,
    ) {
    }
}
