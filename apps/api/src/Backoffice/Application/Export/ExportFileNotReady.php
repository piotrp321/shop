<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\Conflict;

final class ExportFileNotReady extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Plik eksportu nie jest gotowy: pobrać można tylko zakończony eksport.');
    }
}
