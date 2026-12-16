<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Shared\Domain\Exception\Conflict;

final class StaffAccessModifiedConcurrently extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Dostęp pracownika został zmieniony w międzyczasie. Odśwież widok i spróbuj ponownie.');
    }
}
