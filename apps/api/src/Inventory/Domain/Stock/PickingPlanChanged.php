<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The picking plan sent with a shipment no longer fits the stock (docs/features/warehouses/spec.md, R6): it does not
 * cover the lines of the reservation exactly, or it takes more from a warehouse than the warehouse holds. Nothing is
 * taken; the staff member reloads the order and its plan.
 */
final class PickingPlanChanged extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/picking-plan-changed';

    public function __construct()
    {
        parent::__construct('Plan kompletacji się zmienił. Odśwież zamówienie.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
