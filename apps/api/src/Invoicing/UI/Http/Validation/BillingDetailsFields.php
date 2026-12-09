<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Validation;

/**
 * A body with the fields of the billing details of the checkout, as they come (`mixed`), checked by BillingDetailsBody:
 * the details a customer remembers and the buyer a staff member corrects.
 */
interface BillingDetailsFields
{
    public mixed $type { get; }

    public mixed $name { get; }

    public mixed $nip { get; }

    public mixed $street { get; }

    public mixed $postalCode { get; }

    public mixed $city { get; }
}
