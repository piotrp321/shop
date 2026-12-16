<?php

declare(strict_types=1);

namespace App\Shared\Application\Audit;

/**
 * The audit trail of the operations of the staff (docs/features/audit-log/spec.md): one entry per operation, written in
 * the open transaction of the operation, so the change and its entry are committed or rolled back together. The actor,
 * the permission of the route, the route, the client address and the correlation id come from the request; outside a
 * panel request the actor is the system unless the change names one (AuditChange::by()).
 */
interface AuditTrail
{
    /**
     * @throws \LogicException when no transaction is open: an entry outside the transaction of its change could
     *                         outlive a rolled-back change
     */
    public function record(AuditChange $change): void;

    /**
     * The operation found nothing to change (a repeated request, a value already set): no entry, but the check of the
     * coverage of the panel's writes knows the operation was handled on purpose.
     */
    public function noChange(): void;
}
