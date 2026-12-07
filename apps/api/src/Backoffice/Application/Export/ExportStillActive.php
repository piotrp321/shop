<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\Conflict;

final class ExportStillActive extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Eksport jest w toku. Najpierw go anuluj.');
    }
}
