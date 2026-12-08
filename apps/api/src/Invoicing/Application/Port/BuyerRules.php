<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\Buyer;

/**
 * Billing details by the rules of the checkout of Ordering (F1): the buyer normalised, or a refusal of the input with
 * its field and a Polish message.
 */
interface BuyerRules
{
    public function buyerOf(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): Buyer;
}
