<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\UI\Http\Validation\BillingDetailsBody;
use App\Invoicing\UI\Http\Validation\BillingDetailsFields;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/invoices/{invoiceId}/buyer-correction (docs/features/invoicing/spec.md, F10): the buyer as
 * the staff member wants it on the invoice, with the fields and rules of `billingDetails` of the checkout, and the
 * `version` of the invoice they saw. Every key is required (RequiredKeysBody); `nip` is null for a person.
 */
#[OA\Schema(description: 'The corrected buyer of the current invoice of an order.', required: ['version', 'type', 'name', 'nip', 'street', 'postalCode', 'city'])]
#[BillingDetailsBody]
final readonly class CorrectBuyerRequest implements BillingDetailsFields
{
    public const string BAD_VERSION = 'Wersja faktury musi być liczbą całkowitą od 1.';

    public function __construct(
        #[OA\Property(type: 'integer', description: 'The `version` of the invoice the correction is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::BAD_VERSION),
            new Assert\Type('integer', message: self::BAD_VERSION),
            new Assert\Positive(message: self::BAD_VERSION),
        ])]
        public mixed $version,
        #[OA\Property(type: 'string', enum: [BillingProfile::COMPANY, BillingProfile::PERSON], description: 'A company (with a NIP) or a person (without one).')]
        public mixed $type,
        #[OA\Property(type: 'string', maxLength: 200, description: 'The name of the company or the full name of the person, 1 to 200 characters once trimmed by the rule of texts.', example: 'Firma Żółw sp. z o.o.')]
        public mixed $name,
        #[OA\Property(type: 'string', nullable: true, description: 'The NIP of a company: 10 digits beginning with a tax office code (no 0 first, not 00 after it) with a valid checksum, spaces and hyphens allowed and dropped; required for a company, null or empty for a person. Another NIP than the one of the invoice gives a correction to zero and a new invoice.', example: '526-025-02-74')]
        public mixed $nip,
        #[OA\Property(type: 'string', maxLength: 100, description: 'Street and number, 1 to 100 characters once trimmed by the rule of texts.', example: 'ul. Długa 5/3')]
        public mixed $street,
        #[OA\Property(type: 'string', description: 'Polish postal code NN-NNN.', example: '00-950')]
        public mixed $postalCode,
        #[OA\Property(type: 'string', maxLength: 60, description: 'City in Poland, 1 to 60 characters once trimmed by the rule of texts.', example: 'Warszawa')]
        public mixed $city,
    ) {
    }
}
