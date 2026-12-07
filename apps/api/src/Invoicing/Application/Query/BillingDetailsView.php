<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Invoicing\Domain\BillingProfile;

/**
 * The remembered billing details of a customer: `company` with its NIP as 10 digits, or `person` without one.
 */
final readonly class BillingDetailsView
{
    public function __construct(
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
    ) {
    }

    public static function of(BillingProfile $profile): self
    {
        return new self($profile->type, $profile->name, $profile->nip, $profile->street, $profile->postalCode, $profile->city, $profile->country());
    }
}
