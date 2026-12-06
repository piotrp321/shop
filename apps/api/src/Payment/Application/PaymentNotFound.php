<?php

declare(strict_types=1);

namespace App\Payment\Application;

use App\Shared\Domain\Exception\NotFound;

/**
 * A webhook about a session the shop has no payment of (at that provider): a 404, so the provider stops retrying. Also
 * a payment the panel asks for that does not exist.
 */
final class PaymentNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie znaleźliśmy płatności.');
    }
}
