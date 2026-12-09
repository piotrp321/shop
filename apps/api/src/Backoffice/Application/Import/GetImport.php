<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

final readonly class GetImport
{
    public function __construct(public string $id)
    {
    }
}
