<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Nip;
use App\Shared\Domain\Text;

/**
 * The billing details a customer with an account keeps for the next purchases (docs/features/invoicing/spec.md, D2,
 * F4): a company (name, NIP, address) or a person (full name, address), in Poland. The rules and messages are those
 * of the billing details of an order (F1), so the checkout can send what the account holds: the name of 1 to 200
 * characters by the rule of texts, the NIP of a company as its 10 digits (spaces and hyphens dropped, checksum, D12)
 * and none for a person, the street of 1 to 100 characters, the postal code NN-NNN and the city of 1 to 60 characters.
 * BillingProfileTest runs the cases of Ordering against both value objects.
 */
final readonly class BillingProfile
{
    public const string COMPANY = 'company';
    public const string PERSON = 'person';
    public const string POLAND = 'PL';
    public const int MAX_NAME_LENGTH = 200;
    public const int MAX_STREET_LENGTH = 100;
    public const int MAX_CITY_LENGTH = 60;
    private const string DIGITS = '/^[0-9]{10}$/D';
    private const string POSTAL_CODE = '/^[0-9]{2}-[0-9]{3}$/D';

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
     * @param string|null $nip null, empty or white space only is no NIP
     *
     * @throws InvalidBillingProfile the first field that breaks its rule
     */
    public static function of(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): self
    {
        $type = self::typeOf($type);

        return new self($type, self::nameOf($name), self::nipOf($type, $nip), self::streetOf($street), self::postalCodeOf($postalCode), self::cityOf($city));
    }

    /**
     * The details as stored or as copied from an order, without the rules (spec api-input-contract, E7).
     */
    public static function stored(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): self
    {
        return new self($type, $name, $nip, $street, $postalCode, $city);
    }

    /**
     * @throws InvalidBillingProfile
     */
    public static function typeOf(string $type): string
    {
        return \in_array($type, [self::COMPANY, self::PERSON], true) ? $type : throw InvalidBillingProfile::type();
    }

    /**
     * @throws InvalidBillingProfile
     */
    public static function nameOf(string $name): string
    {
        return self::text($name, self::MAX_NAME_LENGTH, InvalidBillingProfile::nameMissing(...), InvalidBillingProfile::nameTooLong(...), InvalidBillingProfile::nameCharacters(...));
    }

    /**
     * The NIP of a company as its 10 digits; null for a person, who gives none.
     *
     * @throws InvalidBillingProfile
     */
    public static function nipOf(string $type, ?string $nip): ?string
    {
        $given = null !== $nip && '' !== Text::normalize($nip);
        if (self::PERSON === $type) {
            return $given ? throw InvalidBillingProfile::nipOfAPerson() : null;
        }
        if (!$given) {
            throw InvalidBillingProfile::nipMissing();
        }
        if (Text::hasForbiddenCharacters($nip) || 1 !== preg_match(self::DIGITS, str_replace([' ', '-'], '', Text::normalize($nip)))) {
            throw InvalidBillingProfile::nipFormat();
        }

        return Nip::digits(Text::normalize($nip)) ?? throw InvalidBillingProfile::nipChecksum();
    }

    /**
     * @throws InvalidBillingProfile
     */
    public static function streetOf(string $street): string
    {
        return self::text($street, self::MAX_STREET_LENGTH, InvalidBillingProfile::streetMissing(...), InvalidBillingProfile::streetTooLong(...), InvalidBillingProfile::streetCharacters(...));
    }

    /**
     * @throws InvalidBillingProfile
     */
    public static function postalCodeOf(string $postalCode): string
    {
        if (Text::hasForbiddenCharacters($postalCode)) {
            throw InvalidBillingProfile::postalCode();
        }
        $trimmed = Text::normalize($postalCode);
        if ('' === $trimmed) {
            throw InvalidBillingProfile::postalCodeMissing();
        }

        return 1 === preg_match(self::POSTAL_CODE, $trimmed) ? $trimmed : throw InvalidBillingProfile::postalCode();
    }

    /**
     * @throws InvalidBillingProfile
     */
    public static function cityOf(string $city): string
    {
        return self::text($city, self::MAX_CITY_LENGTH, InvalidBillingProfile::cityMissing(...), InvalidBillingProfile::cityTooLong(...), InvalidBillingProfile::cityCharacters(...));
    }

    public function country(): string
    {
        return self::POLAND;
    }

    /**
     * @param \Closure(): InvalidBillingProfile $missing
     * @param \Closure(): InvalidBillingProfile $tooLong
     * @param \Closure(): InvalidBillingProfile $characters
     *
     * @throws InvalidBillingProfile
     */
    private static function text(string $text, int $max, \Closure $missing, \Closure $tooLong, \Closure $characters): string
    {
        $trimmed = Text::normalize($text);
        if ('' === $trimmed) {
            throw $missing();
        }
        if (mb_strlen($trimmed) > $max) {
            throw $tooLong();
        }
        if (Text::hasForbiddenCharacters($text)) {
            throw $characters();
        }

        return $trimmed;
    }
}
