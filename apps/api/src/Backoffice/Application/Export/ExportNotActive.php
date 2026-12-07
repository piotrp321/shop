<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\Conflict;

final class ExportNotActive extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Eksport już się zakończył i nie można go anulować.');
    }
}
