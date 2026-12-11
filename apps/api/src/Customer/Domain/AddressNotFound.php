<?php

declare(strict_types=1);

namespace App\Customer\Domain;

use App\Shared\Domain\Exception\NotFound;

/**
 * No saved address with this id among the addresses of the customer: an unknown one and one of another customer are
 * the same answer (404).
 */
final class AddressNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie znaleziono adresu.');
    }
}
