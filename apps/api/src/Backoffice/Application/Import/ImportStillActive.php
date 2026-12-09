<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\Conflict;

final class ImportStillActive extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Import jest w toku. Najpierw go anuluj.');
    }
}
