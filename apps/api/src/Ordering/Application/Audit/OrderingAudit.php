<?php

declare(strict_types=1);

namespace App\Ordering\Application\Audit;

use App\Ordering\Domain\OrderDetails;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of Ordering (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"): an order of the panel,
 * labelled with its number, and a return request of a customer. The text a staff member types to the customer or about
 * the order (a note, a reason) may hold personal data, so an entry has only the marker of it. The history of the
 * order stays the record of its process; the entry says who, by which permission and from where.
 */
final class OrderingAudit
{
    public static function order(): AuditResource
    {
        return new AuditResource(
            'order',
            ['status', 'transition', 'trackingNumber', 'refundState', 'refundAmount', 'returnId', 'warehouseId', 'note', ...OrderDetails::FIELDS],
            ['note', ...array_values(array_diff(OrderDetails::FIELDS, ['pickupPoint', 'billingType']))],
        );
    }

    public static function returnRequest(): AuditResource
    {
        return new AuditResource('return_request', ['status', 'orderNumber', 'returnId', 'rejectionReason'], ['rejectionReason']);
    }
}
