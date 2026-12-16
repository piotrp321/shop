<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\Conflict;

/**
 * The Idempotency-Key of a creation came again with other data than the account it created: nothing is changed and
 * nothing of that account is told.
 */
final class StaffCreationKeyReused extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Ten klucz Idempotency-Key został już użyty dla innych danych. Odśwież formularz i spróbuj ponownie.');
    }
}
