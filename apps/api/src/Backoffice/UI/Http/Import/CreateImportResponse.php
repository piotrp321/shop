<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

final readonly class CreateImportResponse
{
    public function __construct(
        public ImportResponse $import,
        public int $partSize,
        public int $partCount,
    ) {
    }
}
