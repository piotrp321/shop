<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\NotFound;

final class ImportNotFound extends \RuntimeException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie ma takiego importu.');
    }
}
