<?php

declare(strict_types=1);

namespace App\Customer\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A saved address that breaks a rule (docs/features/checkout-delivery/spec.md, D1). The API checks the same rules
 * first with the same messages; the message never contains the submitted value.
 */
final class InvalidAddress extends \DomainException implements InvalidInput
{
    public static function fullName(): self
    {
        return new self('Podaj imię i nazwisko (najwyżej 100 znaków, bez znaków sterujących).');
    }

    public static function phone(): self
    {
        return new self('Podaj 9-cyfrowy numer telefonu.');
    }

    public static function street(): self
    {
        return new self('Podaj ulicę i numer (najwyżej 100 znaków, bez znaków sterujących).');
    }

    public static function postalCode(): self
    {
        return new self('Podaj kod pocztowy w formacie 00-000.');
    }

    public static function city(): self
    {
        return new self('Podaj miejscowość (najwyżej 60 znaków, bez znaków sterujących).');
    }
}
