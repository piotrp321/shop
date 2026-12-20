<?php

declare(strict_types=1);

namespace App\Configuration\Domain;

use App\Shared\Domain\Nip;
use App\Shared\Domain\Text;

/**
 * The seller the invoices name: a name (1 to 200 characters), a NIP (D12) and an address in Poland, the only country
 * (a street with its number of 1 to 100 characters, a postal code NN-NNN, a city of 1 to 60 characters, the limits of
 * a delivery address). The texts follow the rule of texts (Text); the NIP and the postal code have no forbidden
 * character in the value as it came and are checked by their format once trimmed.
 */
final readonly class SellerDetails
{
    public const int MAX_NAME_LENGTH = 200;
    public const int MAX_STREET_LENGTH = 100;
    public const int MAX_CITY_LENGTH = 60;
    public const string POLAND = 'PL';
    private const string POSTAL_CODE_PATTERN = '/^[0-9]{2}-[0-9]{3}$/D';

    private function __construct(
        private string $name,
        private string $nip,
        private string $street,
        private string $postalCode,
        private string $city,
    ) {
    }

    /**
     * @throws InvalidShopSettings
     */
    public static function of(string $name, string $nip, string $street, string $postalCode, string $city): self
    {
        return new self(self::nameOf($name), self::nipOf($nip), self::streetOf($street), self::postalCodeOf($postalCode), self::cityOf($city));
    }

    /**
     * The name as stored once it passes its rules; the rules of each field apart, for the messages of a request.
     *
     * @throws InvalidShopSettings
     */
    public static function nameOf(string $name): string
    {
        return self::text($name, self::MAX_NAME_LENGTH, InvalidShopSettings::nameRequired(...), InvalidShopSettings::nameTooLong(...), InvalidShopSettings::nameCharacters(...));
    }

    /**
     * @throws InvalidShopSettings
     */
    public static function nipOf(string $nip): string
    {
        if (Text::hasForbiddenCharacters($nip)) {
            throw InvalidShopSettings::nip();
        }

        $normalized = Text::normalize($nip);
        $digits = str_replace([' ', '-'], '', $normalized);
        if (1 === preg_match('/^[0-9]{10}$/D', $digits) && !Nip::hasTaxOfficeCode($digits)) {
            throw InvalidShopSettings::nipTaxOfficeCode();
        }

        return Nip::digits($normalized) ?? throw InvalidShopSettings::nip();
    }

    /**
     * @throws InvalidShopSettings
     */
    public static function streetOf(string $street): string
    {
        return self::text($street, self::MAX_STREET_LENGTH, InvalidShopSettings::streetRequired(...), InvalidShopSettings::streetTooLong(...), InvalidShopSettings::streetCharacters(...));
    }

    /**
     * @throws InvalidShopSettings
     */
    public static function postalCodeOf(string $postalCode): string
    {
        if (Text::hasForbiddenCharacters($postalCode)) {
            throw InvalidShopSettings::postalCode();
        }
        $trimmed = Text::normalize($postalCode);
        if (1 !== preg_match(self::POSTAL_CODE_PATTERN, $trimmed)) {
            throw InvalidShopSettings::postalCode();
        }

        return $trimmed;
    }

    /**
     * @throws InvalidShopSettings
     */
    public static function cityOf(string $city): string
    {
        return self::text($city, self::MAX_CITY_LENGTH, InvalidShopSettings::cityRequired(...), InvalidShopSettings::cityTooLong(...), InvalidShopSettings::cityCharacters(...));
    }

    /**
     * The seller as stored, without the rules: settings stored before a stricter rule are still read (spec
     * api-input-contract, E7); only a revision goes through of().
     */
    public static function stored(string $name, string $nip, string $street, string $postalCode, string $city): self
    {
        return new self($name, $nip, $street, $postalCode, $city);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function nip(): string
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
        return self::POLAND;
    }

    /**
     * @param \Closure(): InvalidShopSettings $required
     * @param \Closure(): InvalidShopSettings $tooLong
     * @param \Closure(): InvalidShopSettings $characters
     */
    private static function text(string $value, int $maxLength, \Closure $required, \Closure $tooLong, \Closure $characters): string
    {
        if (Text::hasForbiddenCharacters($value)) {
            throw $characters();
        }
        $trimmed = Text::normalize($value);
        if ('' === $trimmed) {
            throw $required();
        }
        if (mb_strlen($trimmed) > $maxLength) {
            throw $tooLong();
        }

        return $trimmed;
    }
}
