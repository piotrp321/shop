<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\Conflict;

final class ImportReportNotReady extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Ten import nie ma raportu błędów.');
    }
}
