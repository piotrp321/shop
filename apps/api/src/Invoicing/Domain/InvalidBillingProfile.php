<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Remembered billing details that break a rule (docs/features/invoicing/spec.md, F4): the field it concerns and
 * a Polish message without the submitted value, the messages of the billing details of an order (F1).
 */
final class InvalidBillingProfile extends \DomainException implements InvalidInput
{
    private function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function type(): self
    {
        return new self('type', 'Wybierz firmę albo osobę prywatną.');
    }

    public static function nameMissing(): self
    {
        return new self('name', 'Nazwa albo imię i nazwisko są wymagane.');
    }

    public static function nameTooLong(): self
    {
        return new self('name', \sprintf('Nazwa albo imię i nazwisko mogą mieć najwyżej %d znaków.', BillingProfile::MAX_NAME_LENGTH));
    }

    public static function nameCharacters(): self
    {
        return new self('name', 'Nazwa albo imię i nazwisko zawierają niedozwolone znaki.');
    }

    public static function nipMissing(): self
    {
        return new self('nip', 'NIP jest wymagany dla firmy.');
    }

    public static function nipFormat(): self
    {
        return new self('nip', 'NIP musi mieć 10 cyfr.');
    }

    public static function nipChecksum(): self
    {
        return new self('nip', 'NIP ma niepoprawną sumę kontrolną.');
    }

    public static function nipOfAPerson(): self
    {
        return new self('nip', 'Osoba prywatna nie podaje NIP.');
    }

    public static function streetMissing(): self
    {
        return new self('street', 'Ulica i numer są wymagane.');
    }

    public static function streetTooLong(): self
    {
        return new self('street', \sprintf('Ulica i numer mogą mieć najwyżej %d znaków.', BillingProfile::MAX_STREET_LENGTH));
    }

    public static function streetCharacters(): self
    {
        return new self('street', 'Ulica i numer zawierają niedozwolone znaki.');
    }

    public static function postalCodeMissing(): self
    {
        return new self('postalCode', 'Kod pocztowy jest wymagany.');
    }

    public static function postalCode(): self
    {
        return new self('postalCode', 'Podaj kod pocztowy w formacie 00-000.');
    }

    public static function cityMissing(): self
    {
        return new self('city', 'Miejscowość jest wymagana.');
    }

    public static function cityTooLong(): self
    {
        return new self('city', \sprintf('Miejscowość może mieć najwyżej %d znaków.', BillingProfile::MAX_CITY_LENGTH));
    }

    public static function cityCharacters(): self
    {
        return new self('city', 'Miejscowość zawiera niedozwolone znaki.');
    }
}
