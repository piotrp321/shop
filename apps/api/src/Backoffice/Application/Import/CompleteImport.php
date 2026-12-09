<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class CompleteImport
{
    /**
     * @param array<int, string> $parts number => ETag
     */
    public function __construct(
        public string $id,
        public array $parts,
        public string $staffId,
        public string $staffName,
        public ?string $clientIp,
    ) {
    }
}
