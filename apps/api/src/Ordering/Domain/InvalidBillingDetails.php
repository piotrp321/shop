<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Billing details of an order that break a rule (docs/features/invoicing/spec.md, F1): the field of `billingDetails`
 * it concerns and a Polish message without the submitted value. The API checks the same rules first, at the field.
 */
final class InvalidBillingDetails extends \DomainException implements InvalidInput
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
        return new self('name', \sprintf('Nazwa albo imię i nazwisko mogą mieć najwyżej %d znaków.', BillingDetails::MAX_NAME_LENGTH));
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

    public static function nipTaxOfficeCode(): self
    {
        return new self('nip', 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.');
    }

    public static function nipChecksum(): self
    {
        return new self('nip', 'NIP ma niepoprawną sumę kontrolną.');
    }

    public static function nipOfAPerson(): self
    {
        return new self('nip', 'Osoba prywatna nie podaje NIP.');
    }

    public static function address(string $field, InvalidOrderInput $refused): self
    {
        return new self($field, $refused->getMessage());
    }
}
