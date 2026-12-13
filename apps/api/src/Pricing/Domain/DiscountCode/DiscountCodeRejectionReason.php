<?php

declare(strict_types=1);

namespace App\Pricing\Domain\DiscountCode;

/**
 * Why a code gives no discount (decision D6), in the order they are checked.
 */
enum DiscountCodeRejectionReason: string
{
    /** Unknown, disabled, not started yet or expired: one message for all of them. */
    case Invalid = 'invalid';
    case UsedUp = 'used_up';
    case BelowMinimum = 'below_minimum';
    /** Valid, but it does not combine with the discounts of a lower total, which win (R5); its usage stays free. */
    case NotCombinable = 'not_combinable';
    /** Valid, but no item of the basket may take it (each in a catalog promotion it does not combine with, R10). */
    case NoEligibleItems = 'no_eligible_items';
}
