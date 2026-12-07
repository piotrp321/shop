<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A signed address of the file of an export.', required: ['url'])]
final readonly class ExportDownloadResponse
{
    public function __construct(
        #[OA\Property(format: 'uri', description: 'A GET address of the file, valid for 60 seconds; the file comes as an attachment with its name.')]
        public string $url,
    ) {
    }
}
