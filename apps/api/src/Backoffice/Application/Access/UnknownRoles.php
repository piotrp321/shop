<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A role given to a staff member does not exist (anymore).
 */
final class UnknownRoles extends \RuntimeException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Co najmniej jedna z wybranych ról nie istnieje. Odśwież widok i spróbuj ponownie.');
    }
}
