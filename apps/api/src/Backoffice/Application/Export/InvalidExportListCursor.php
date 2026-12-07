<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\InvalidInput;

final class InvalidExportListCursor extends \RuntimeException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Nieprawidłowy kursor listy eksportów.');
    }
}
