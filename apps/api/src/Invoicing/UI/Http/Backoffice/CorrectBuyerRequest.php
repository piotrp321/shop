<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Invoicing\UI\Http\Validation\BillingDetailsBody;
use App\Invoicing\UI\Http\Validation\BillingDetailsFields;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/invoices/{invoiceId}/buyer-correction (docs/features/invoicing/spec.md, F10): the buyer as
 * the staff member wants it on the invoice, with the fields and rules of `billingDetails` of the checkout, and the
 * `version` of the invoice they saw. Every key is required (RequiredKeysBody); `nip` is null for a person.
 */
#[BillingDetailsBody]
final readonly class CorrectBuyerRequest implements BillingDetailsFields
{
    public const string BAD_VERSION = 'Wersja faktury musi być liczbą całkowitą od 1.';

    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::BAD_VERSION),
            new Assert\Type('integer', message: self::BAD_VERSION),
            new Assert\Positive(message: self::BAD_VERSION),
        ])]
        public mixed $version,
        public mixed $type,
        public mixed $name,
        public mixed $nip,
        public mixed $street,
        public mixed $postalCode,
        public mixed $city,
    ) {
    }
}
