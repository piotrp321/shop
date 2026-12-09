<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\Conflict;

final class ImportNotPending extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Plik tego importu został już wysłany albo import się zakończył.');
    }
}
