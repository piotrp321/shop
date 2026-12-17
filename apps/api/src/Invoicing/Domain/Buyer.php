<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The buyer copied onto a document (docs/features/invoicing/spec.md, D2): a company with its NIP, a person without
 * one, or nobody when the retention removed the personal data (D10), which the documents show as "Dane usunięte".
 * The texts are copies of the order, kept as they are.
 */
final readonly class Buyer
{
    public const string COMPANY = 'company';
    public const string PERSON = 'person';
    public const string REMOVED = 'removed';

    private function __construct(
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
    ) {
    }

    public static function company(string $name, string $nip, string $street, string $postalCode, string $city, string $country): self
    {
        return new self(self::COMPANY, $name, $nip, $street, $postalCode, $city, $country);
    }

    public static function person(string $name, string $street, string $postalCode, string $city, string $country): self
    {
        return new self(self::PERSON, $name, null, $street, $postalCode, $city, $country);
    }

    public static function removed(): self
    {
        return new self(self::REMOVED, '', null, '', '', '', '');
    }

    /**
     * A buyer as stored.
     *
     * @throws \InvalidArgumentException an unknown type
     */
    public static function stored(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city, string $country): self
    {
        if (!\in_array($type, [self::COMPANY, self::PERSON, self::REMOVED], true)) {
            throw new \InvalidArgumentException('A buyer is a company, a person or removed.');
        }

        return new self($type, $name, $nip, $street, $postalCode, $city, $country);
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->name === $other->name && $this->nip === $other->nip
            && $this->street === $other->street && $this->postalCode === $other->postalCode && $this->city === $other->city
            && $this->country === $other->country;
    }

    public function isRemoved(): bool
    {
        return self::REMOVED === $this->type;
    }
}
