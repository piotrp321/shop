<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class CreateImport
{
    public function __construct(
        public string $id,
        public string $type,
        public string $fileName,
        public int $size,
        public string $staffId,
        public string $staffName,
        public ?string $clientIp,
    ) {
    }
}
