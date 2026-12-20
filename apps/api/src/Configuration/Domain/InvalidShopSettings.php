<?php

declare(strict_types=1);

namespace App\Configuration\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A setting breaks a rule of its value. The field names the place of the value in a request (the HTTP layer shows the
 * message at that field); the message is Polish text for the administrator, without the value.
 */
final class InvalidShopSettings extends \DomainException implements InvalidInput
{
    public const string SELLER_NAME = 'sellerName';
    public const string SELLER_NIP = 'sellerNip';
    public const string SELLER_STREET = 'sellerStreet';
    public const string SELLER_POSTAL_CODE = 'sellerPostalCode';
    public const string SELLER_CITY = 'sellerCity';

    private function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function nameRequired(): self
    {
        return new self(self::SELLER_NAME, 'Nazwa sprzedawcy jest wymagana.');
    }

    public static function nameTooLong(): self
    {
        return new self(self::SELLER_NAME, 'Nazwa sprzedawcy może mieć najwyżej 200 znaków.');
    }

    public static function nameCharacters(): self
    {
        return new self(self::SELLER_NAME, 'Nazwa sprzedawcy zawiera niedozwolone znaki.');
    }

    public static function nip(): self
    {
        return new self(self::SELLER_NIP, 'NIP musi mieć 10 cyfr i poprawną sumę kontrolną.');
    }

    public static function nipTaxOfficeCode(): self
    {
        return new self(self::SELLER_NIP, 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.');
    }

    public static function streetRequired(): self
    {
        return new self(self::SELLER_STREET, 'Ulica jest wymagana.');
    }

    public static function streetTooLong(): self
    {
        return new self(self::SELLER_STREET, 'Ulica może mieć najwyżej 100 znaków.');
    }

    public static function streetCharacters(): self
    {
        return new self(self::SELLER_STREET, 'Ulica zawiera niedozwolone znaki.');
    }

    public static function postalCode(): self
    {
        return new self(self::SELLER_POSTAL_CODE, 'Kod pocztowy musi mieć format 00-000.');
    }

    public static function cityRequired(): self
    {
        return new self(self::SELLER_CITY, 'Miejscowość jest wymagana.');
    }

    public static function cityTooLong(): self
    {
        return new self(self::SELLER_CITY, 'Miejscowość może mieć najwyżej 60 znaków.');
    }

    public static function cityCharacters(): self
    {
        return new self(self::SELLER_CITY, 'Miejscowość zawiera niedozwolone znaki.');
    }
}
