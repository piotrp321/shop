<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Shared\Domain\Exception\Conflict;

final class RoleModifiedConcurrently extends \RuntimeException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Rola została zmieniona w międzyczasie. Odśwież widok i spróbuj ponownie.');
    }
}
