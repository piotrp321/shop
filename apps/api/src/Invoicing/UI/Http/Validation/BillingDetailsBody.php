<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * The body of PUT /api/v1/me/billing-details (docs/features/invoicing/spec.md, F4): `type`, `name`, `nip`, `street`,
 * `postalCode` and `city`, each checked by the rules of BillingProfile (applied, not copied), each field with at most
 * one violation at its key, as `billingDetails` of an order (F1).
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class BillingDetailsBody extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
