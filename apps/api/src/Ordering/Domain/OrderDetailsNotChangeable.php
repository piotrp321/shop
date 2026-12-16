<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The details of an order (contact, address, pickup point, billing details) are corrected only before the shipment
 * and only while the order still has its personal data (docs/features/order-edit/spec.md, E2).
 */
final class OrderDetailsNotChangeable extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/order-details-not-changeable';

    public static function status(): self
    {
        return new self('Dane można zmienić tylko w zamówieniu nowym albo opłaconym, przed wysyłką.');
    }

    public static function personalDataRemoved(): self
    {
        return new self('Dane osobowe tego zamówienia zostały usunięte.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
