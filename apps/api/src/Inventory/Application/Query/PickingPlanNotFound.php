<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Shared\Domain\Exception\NotFound;

/**
 * Only an active reservation has a picking plan: a released or committed one leaves no more stock.
 */
final class PickingPlanNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Rezerwacja nie istnieje albo nie jest już aktywna.');
    }
}
