<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * The request changed since the version the staff member saw.
 */
final class ReturnRequestModifiedConcurrently extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Zgłoszenie zostało w międzyczasie zmienione. Odśwież widok.');
    }
}
