<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\InvalidBillingProfile;

/**
 * Billing details by the rules of the checkout of Ordering (F1), for the remembered details of an account (F4).
 */
interface BillingRules
{
    /**
     * The details normalised (trimmed, the NIP as its 10 digits, none for a person).
     *
     * @throws InvalidBillingProfile the first field that breaks its rule, with the message of Ordering
     */
    public function profileOf(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): BillingProfile;
}
