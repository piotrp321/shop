<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class IssueImportPartUrls
{
    /**
     * @param array<int, string> $parts number => SHA-256 in base64
     */
    public function __construct(
        public string $id,
        public array $parts,
    ) {
    }
}
