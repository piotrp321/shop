<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * `billingDetails` of an order request (docs/features/invoicing/spec.md, F1): `null` or no key is none; otherwise a
 * JSON object with `type`, `name`, `nip`, `street`, `postalCode` and `city`, each checked by the rules of
 * BillingDetails (applied, not copied), each field with at most one violation at `billingDetails.<field>`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class BillingDetailsFormat extends Constraint
{
    public function __construct(public string $message = 'Dane do faktury muszą być obiektem.', ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
