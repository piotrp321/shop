<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The billing details a customer with an account keeps for the next purchases (docs/features/invoicing/spec.md, D2,
 * F4): a company (name, NIP, address) or a person (full name, address), in Poland. The rules are those of the billing
 * details of an order (F1), applied by Ordering (Application\Port\BillingRules); this object only carries the result.
 */
final readonly class BillingProfile
{
    public const string COMPANY = 'company';
    public const string PERSON = 'person';
    public const string POLAND = 'PL';

    private function __construct(
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
    ) {
    }

    /**
     * The details as checked by the rules, as stored or as copied from an order (spec api-input-contract, E7).
     */
    public static function stored(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): self
    {
        return new self($type, $name, $nip, $street, $postalCode, $city);
    }

    public function country(): string
    {
        return self::POLAND;
    }
}
