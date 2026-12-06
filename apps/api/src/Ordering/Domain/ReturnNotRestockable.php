<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The goods of an order go back on the stock only once, and only after its return (P4 of
 * docs/features/order-management/spec.md).
 */
final class ReturnNotRestockable extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/return-not-restockable';

    public function __construct()
    {
        parent::__construct('Towar tego zamówienia nie czeka na przyjęcie na stan.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
