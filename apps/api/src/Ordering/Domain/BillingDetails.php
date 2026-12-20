<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Nip;
use App\Shared\Domain\Text;

/**
 * Other details for the invoice of an order than the buyer's contact and shipping address (docs/features/invoicing/
 * spec.md, D2, F1), frozen at the placement: a company (name, NIP, address) or a person (full name, address). The
 * name follows the rule of texts (1 to 200 characters); the NIP of a company is kept as its 10 digits, spaces and
 * hyphens dropped, checked locally by its checksum (D12); a person has none. The address has the rules of the shipping
 * address (ShippingAddress), in Poland.
 */
final readonly class BillingDetails
{
    public const string COMPANY = 'company';
    public const string PERSON = 'person';
    public const int MAX_NAME_LENGTH = 200;
    private const string DIGITS = '/^[0-9]{10}$/D';

    private function __construct(
        private string $type,
        private string $name,
        private ?string $nip,
        private string $street,
        private string $postalCode,
        private string $city,
    ) {
    }

    /**
     * @param string|null $nip null, empty or white space only is no NIP
     *
     * @throws InvalidBillingDetails the first field that breaks its rule
     */
    public static function of(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): self
    {
        $type = self::typeOf($type);

        return new self(
            $type,
            self::nameOf($name),
            self::nipOf($type, $nip),
            self::streetOf($street),
            self::postalCodeOf($postalCode),
            self::cityOf($city),
        );
    }

    /**
     * The details as stored, without the rules (spec api-input-contract, E7).
     */
    public static function stored(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): self
    {
        return new self($type, $name, $nip, $street, $postalCode, $city);
    }

    /**
     * @throws InvalidBillingDetails
     */
    public static function typeOf(string $type): string
    {
        return \in_array($type, [self::COMPANY, self::PERSON], true) ? $type : throw InvalidBillingDetails::type();
    }

    /**
     * @throws InvalidBillingDetails
     */
    public static function nameOf(string $name): string
    {
        $trimmed = Text::normalize($name);
        if ('' === $trimmed) {
            throw InvalidBillingDetails::nameMissing();
        }
        if (mb_strlen($trimmed) > self::MAX_NAME_LENGTH) {
            throw InvalidBillingDetails::nameTooLong();
        }
        if (Text::hasForbiddenCharacters($name)) {
            throw InvalidBillingDetails::nameCharacters();
        }

        return $trimmed;
    }

    /**
     * The NIP of a company as its 10 digits; null for a person, who gives none.
     *
     * @throws InvalidBillingDetails
     */
    public static function nipOf(string $type, ?string $nip): ?string
    {
        $given = null !== $nip && '' !== Text::normalize($nip);
        if (self::PERSON === $type) {
            return $given ? throw InvalidBillingDetails::nipOfAPerson() : null;
        }
        if (!$given) {
            throw InvalidBillingDetails::nipMissing();
        }
        $digits = str_replace([' ', '-'], '', Text::normalize($nip));
        if (Text::hasForbiddenCharacters($nip) || 1 !== preg_match(self::DIGITS, $digits)) {
            throw InvalidBillingDetails::nipFormat();
        }
        if (!Nip::hasTaxOfficeCode($digits)) {
            throw InvalidBillingDetails::nipTaxOfficeCode();
        }

        return Nip::digits(Text::normalize($nip)) ?? throw InvalidBillingDetails::nipChecksum();
    }

    /**
     * @throws InvalidBillingDetails
     */
    public static function streetOf(string $street): string
    {
        return self::address('street', static fn (): string => ShippingAddress::streetOf($street));
    }

    /**
     * @throws InvalidBillingDetails
     */
    public static function postalCodeOf(string $postalCode): string
    {
        return self::address('postalCode', static fn (): string => ShippingAddress::postalCodeOf($postalCode));
    }

    /**
     * @throws InvalidBillingDetails
     */
    public static function cityOf(string $city): string
    {
        return self::address('city', static fn (): string => ShippingAddress::cityOf($city));
    }

    /**
     * @param \Closure(): string $rule a rule of ShippingAddress
     *
     * @throws InvalidBillingDetails
     */
    private static function address(string $field, \Closure $rule): string
    {
        try {
            return $rule();
        } catch (InvalidOrderInput $refused) {
            throw InvalidBillingDetails::address($field, $refused);
        }
    }

    public function type(): string
    {
        return $this->type;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function nip(): ?string
    {
        return $this->nip;
    }

    public function street(): string
    {
        return $this->street;
    }

    public function postalCode(): string
    {
        return $this->postalCode;
    }

    public function city(): string
    {
        return $this->city;
    }

    public function country(): string
    {
        return ShippingAddress::POLAND;
    }
}
