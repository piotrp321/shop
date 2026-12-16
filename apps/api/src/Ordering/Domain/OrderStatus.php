<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The statuses of the cycle of an order: a new order is paid or, left unpaid past its deadline, cancelled; staff
 * ship a paid order (or cancel it before shipping), mark it delivered and register its return. The transitions staff
 * may make from each status are listed here only (allowedStaffTransitions()).
 */
enum OrderStatus: string
{
    case New = 'new';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Returned = 'returned';

    /**
     * The table of the transitions of staff: the only place of the rule.
     *
     * @return list<StaffTransition>
     */
    public function allowedStaffTransitions(): array
    {
        return match ($this) {
            self::New => [StaffTransition::Cancel],
            self::Paid => [StaffTransition::Ship, StaffTransition::Cancel],
            self::Shipped => [StaffTransition::Deliver, StaffTransition::Return],
            self::Delivered => [StaffTransition::Return],
            self::Cancelled, self::Returned => [],
        };
    }

    public function allowsStaff(StaffTransition $transition): bool
    {
        return \in_array($transition, $this->allowedStaffTransitions(), true);
    }

    /**
     * Whether the tracking number of the shipment may be added, corrected or removed: while the order is shipped or
     * delivered (P18 of docs/features/delivery/spec.md), the only place of the rule.
     */
    public function allowsTrackingNumberChange(): bool
    {
        return self::Shipped === $this || self::Delivered === $this;
    }

    /**
     * Whether staff may correct the contact, the shipping address, the pickup point and the billing details: before
     * the shipment, while the order is new or paid (docs/features/order-edit/spec.md, E2), the only place of the rule.
     */
    public function allowsDetailsChange(): bool
    {
        return self::New === $this || self::Paid === $this;
    }

    /**
     * Whether a payment paid the order and it went on from there without a cancellation: paid, shipped, delivered
     * or returned.
     */
    public function isPaidFor(): bool
    {
        return match ($this) {
            self::Paid, self::Shipped, self::Delivered, self::Returned => true,
            self::New, self::Cancelled => false,
        };
    }
}
