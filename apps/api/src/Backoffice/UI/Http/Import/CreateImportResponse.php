<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A new import job and how to cut its file into parts.', required: ['import', 'partSize', 'partCount'])]
final readonly class CreateImportResponse
{
    public function __construct(
        #[OA\Property(ref: new Model(type: ImportResponse::class))]
        public ImportResponse $import,
        #[OA\Property(description: 'The bytes of every part but the last one.')]
        public int $partSize,
        #[OA\Property(description: 'The number of parts, numbered from 1.')]
        public int $partCount,
    ) {
    }
}
