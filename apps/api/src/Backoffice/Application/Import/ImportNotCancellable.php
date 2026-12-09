<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\Conflict;

final class ImportNotCancellable extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Import już się zakończył i nie można go anulować.');
    }
}
