<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\NotFound;

/**
 * No such request (also for an id that is no UUID).
 */
final class ReturnRequestNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie znaleziono zgłoszenia.');
    }
}
