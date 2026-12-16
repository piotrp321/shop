<?php

declare(strict_types=1);

namespace App\Customer\Domain;

use App\Shared\Domain\Text;

/**
 * The values of a saved address: a full name and a phone for the courier, a street, a postal code and a city in
 * Poland. The rules are the ones of the contact and the shipping address of an order (Text: no forbidden character,
 * trimmed ends, a visible character); the phone is kept as +48 and 9 digits, as the order keeps it.
 */
final readonly class Address
{
    public const int MAX_FULL_NAME_LENGTH = 100;
    public const int MAX_STREET_LENGTH = 100;
    public const int MAX_CITY_LENGTH = 60;
    private const string PHONE_PATTERN = '/^(?:\+48)?([0-9]{9})$/D';
    private const string POSTAL_CODE_PATTERN = '/^[0-9]{2}-[0-9]{3}$/D';

    private function __construct(
        public string $fullName,
        public string $phone,
        public string $street,
        public string $postalCode,
        public string $city,
    ) {
    }

    /**
     * @throws InvalidAddress
     */
    public static function of(string $fullName, string $phone, string $street, string $postalCode, string $city): self
    {
        $postal = Text::normalize($postalCode);
        if (Text::hasForbiddenCharacters($postalCode) || 1 !== preg_match(self::POSTAL_CODE_PATTERN, $postal)) {
            throw InvalidAddress::postalCode();
        }
        if (Text::hasForbiddenCharacters($phone) || 1 !== preg_match(self::PHONE_PATTERN, str_replace([' ', '-'], '', Text::normalize($phone)), $matches)) {
            throw InvalidAddress::phone();
        }

        return new self(
            self::text($fullName, self::MAX_FULL_NAME_LENGTH) ?? throw InvalidAddress::fullName(),
            '+48'.$matches[1],
            self::text($street, self::MAX_STREET_LENGTH) ?? throw InvalidAddress::street(),
            $postal,
            self::text($city, self::MAX_CITY_LENGTH) ?? throw InvalidAddress::city(),
        );
    }

    /**
     * An address as stored, without the rules.
     */
    public static function stored(string $fullName, string $phone, string $street, string $postalCode, string $city): self
    {
        return new self($fullName, $phone, $street, $postalCode, $city);
    }

    public function equals(self $other): bool
    {
        return $this == $other;
    }

    private static function text(string $value, int $max): ?string
    {
        $trimmed = Text::normalize($value);
        $length = mb_strlen($trimmed);

        return 0 === $length || $length > $max || Text::hasForbiddenCharacters($value) ? null : $trimmed;
    }
}
