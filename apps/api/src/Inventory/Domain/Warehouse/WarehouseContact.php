<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Text;

/**
 * The optional address and contact data of a warehouse (docs/features/warehouses/spec.md): the street with the number,
 * the postal code, the city, the contact person, the e-mail address and the phone. Every part is a text by the rule of
 * texts (Text) or none: a part without a visible character once trimmed is none. The e-mail keeps its letter case; the
 * phone takes digits, spaces, "+", "-" and parentheses only.
 */
final readonly class WarehouseContact
{
    public const int MAX_STREET = 200;
    public const int MAX_POSTAL_CODE = 20;
    public const int MAX_CITY = 100;
    public const int MAX_CONTACT_PERSON = 100;
    public const int MAX_EMAIL = 254;
    public const int MAX_PHONE = 30;

    private const string EMAIL_PATTERN = '/^[A-Za-z0-9._%+\'-]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/D';
    private const string PHONE_PATTERN = '/^[0-9 +()-]+$/D';

    private function __construct(
        private ?string $street,
        private ?string $postalCode,
        private ?string $city,
        private ?string $contactPerson,
        private ?string $email,
        private ?string $phone,
    ) {
    }

    /**
     * @throws InvalidWarehouse
     */
    public static function of(
        ?string $street = null,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $contactPerson = null,
        ?string $email = null,
        ?string $phone = null,
    ): self {
        $email = self::text($email, self::MAX_EMAIL, InvalidWarehouse::email(...));
        if (null !== $email && 1 !== preg_match(self::EMAIL_PATTERN, $email)) {
            throw InvalidWarehouse::email();
        }
        $phone = self::text($phone, self::MAX_PHONE, InvalidWarehouse::phone(...));
        if (null !== $phone && 1 !== preg_match(self::PHONE_PATTERN, $phone)) {
            throw InvalidWarehouse::phone();
        }

        return new self(
            self::text($street, self::MAX_STREET, InvalidWarehouse::street(...)),
            self::text($postalCode, self::MAX_POSTAL_CODE, InvalidWarehouse::postalCode(...)),
            self::text($city, self::MAX_CITY, InvalidWarehouse::city(...)),
            self::text($contactPerson, self::MAX_CONTACT_PERSON, InvalidWarehouse::contactPerson(...)),
            $email,
            $phone,
        );
    }

    public static function none(): self
    {
        return new self(null, null, null, null, null, null);
    }

    public function street(): ?string
    {
        return $this->street;
    }

    public function postalCode(): ?string
    {
        return $this->postalCode;
    }

    public function city(): ?string
    {
        return $this->city;
    }

    public function contactPerson(): ?string
    {
        return $this->contactPerson;
    }

    public function email(): ?string
    {
        return $this->email;
    }

    public function phone(): ?string
    {
        return $this->phone;
    }

    public function equals(self $other): bool
    {
        return $this->street === $other->street && $this->postalCode === $other->postalCode && $this->city === $other->city
            && $this->contactPerson === $other->contactPerson && $this->email === $other->email && $this->phone === $other->phone;
    }

    /**
     * @param \Closure(): InvalidWarehouse $refusal
     *
     * @throws InvalidWarehouse
     */
    private static function text(?string $value, int $maxLength, \Closure $refusal): ?string
    {
        if (null === $value) {
            return null;
        }
        if (Text::hasForbiddenCharacters($value)) {
            throw $refusal();
        }
        $trimmed = Text::normalize($value);
        if ('' === $trimmed) {
            return null;
        }
        if (Text::length($trimmed) > $maxLength) {
            throw $refusal();
        }

        return $trimmed;
    }
}
