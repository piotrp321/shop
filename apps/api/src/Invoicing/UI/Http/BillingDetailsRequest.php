<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http;

use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\UI\Http\Validation\BillingDetailsBody;
use App\Invoicing\UI\Http\Validation\BillingDetailsFields;
use OpenApi\Attributes as OA;

/**
 * Body of PUT /api/v1/me/billing-details: the billing details as the customer wants them remembered, the shape and
 * rules of `billingDetails` of an order (docs/features/invoicing/spec.md, F1, F4).
 */
#[OA\Schema(description: 'Billing details to remember: a company with a NIP or a person without one, in Poland.', required: ['type', 'name', 'street', 'postalCode', 'city'])]
#[BillingDetailsBody]
final readonly class BillingDetailsRequest implements BillingDetailsFields
{
    public function __construct(
        #[OA\Property(type: 'string', enum: [BillingProfile::COMPANY, BillingProfile::PERSON], description: 'A company (with a NIP) or a person (without one).')]
        public mixed $type = null,
        #[OA\Property(type: 'string', maxLength: 200, description: 'The name of the company or the full name of the person, 1 to 200 characters once trimmed by the rule of texts.', example: 'Firma Żółw sp. z o.o.')]
        public mixed $name = null,
        #[OA\Property(type: 'string', nullable: true, description: 'The NIP of a company: 10 digits beginning with a tax office code (no 0 first, not 00 after it) with a valid checksum, spaces and hyphens allowed and dropped; required for a company, none (`null`, empty or no key) for a person.', example: '526-025-02-74')]
        public mixed $nip = null,
        #[OA\Property(type: 'string', maxLength: 100, description: 'Street and number, 1 to 100 characters once trimmed by the rule of texts.', example: 'ul. Długa 5/3')]
        public mixed $street = null,
        #[OA\Property(type: 'string', description: 'Polish postal code NN-NNN.', example: '00-950')]
        public mixed $postalCode = null,
        #[OA\Property(type: 'string', maxLength: 60, description: 'City in Poland, 1 to 60 characters once trimmed by the rule of texts.', example: 'Warszawa')]
        public mixed $city = null,
    ) {
    }
}
