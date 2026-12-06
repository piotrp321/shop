<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A variant of a returned order to put back on the stock was deleted from the catalogue, so it has no stock to receive
 * into; the staff member restocks 0 of it.
 */
final class ReturnedVariantMissing extends \DomainException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Części produktów nie ma już w katalogu. Przy tych pozycjach wpisz 0.');
    }
}
