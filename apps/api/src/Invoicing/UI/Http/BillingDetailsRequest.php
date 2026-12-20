<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http;

use App\Invoicing\UI\Http\Validation\BillingDetailsBody;
use App\Invoicing\UI\Http\Validation\BillingDetailsFields;

/**
 * Body of PUT /api/v1/me/billing-details: the billing details as the customer wants them remembered, the shape and
 * rules of `billingDetails` of an order (docs/features/invoicing/spec.md, F1, F4).
 */
#[BillingDetailsBody]
final readonly class BillingDetailsRequest implements BillingDetailsFields
{
    public function __construct(
        public mixed $type = null,
        public mixed $name = null,
        public mixed $nip = null,
        public mixed $street = null,
        public mixed $postalCode = null,
        public mixed $city = null,
    ) {
    }
}
