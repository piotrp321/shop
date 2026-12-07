<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\Conflict;

final class ExportStorageFull extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Brak miejsca na nowe eksporty. Usuń stare pliki eksportów i spróbuj ponownie.');
    }
}
