<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

use App\Shared\Domain\Exception\NotFound;

final class AuditEntryNotFound extends \RuntimeException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie ma takiego wpisu dziennika zmian.');
    }
}
