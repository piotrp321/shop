<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * A body with the billing details (BillingDetailsFields: PUT /api/v1/me/billing-details, F4, and the correction of the
 * buyer in the panel, F10 of docs/features/invoicing/spec.md): `type`, `name`, `nip`, `street`, `postalCode` and
 * `city`, checked by the rules of `billingDetails` of an order (F1, applied by Ordering): the first field that breaks
 * its rule gets one violation at its key.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class BillingDetailsBody extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
