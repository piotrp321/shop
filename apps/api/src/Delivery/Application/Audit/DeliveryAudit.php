<?php

declare(strict_types=1);

namespace App\Delivery\Application\Audit;

use App\Delivery\Domain\DeliveryMethod;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resource of a delivery method (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"): the terms the
 * customer sees and pays, with the amounts in grosze.
 */
final class DeliveryAudit
{
    public static function method(): AuditResource
    {
        return new AuditResource('delivery_method', [
            'name', 'description', 'priceGross', 'freeFromGross', 'active', 'position', 'trackingUrlTemplate', 'kind',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function methodState(DeliveryMethod $method): array
    {
        return [
            'name' => $method->name()->toString(),
            'description' => $method->description()->toString(),
            'priceGross' => $method->price()->gross(),
            'freeFromGross' => $method->freeFrom()?->gross(),
            'active' => $method->isActive(),
            'position' => $method->position()->value(),
            'trackingUrlTemplate' => $method->trackingUrlTemplate()?->toString(),
            'kind' => $method->kind()->value,
        ];
    }
}
