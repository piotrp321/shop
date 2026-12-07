<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class ApproveImport
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffName,
    ) {
    }
}
