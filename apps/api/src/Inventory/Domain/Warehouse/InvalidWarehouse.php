<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A code, a name, a priority or a part of the address and contact data of a warehouse breaking its rule. The request classes check the same rules first, at
 * the field; this is the line of defence of the domain. The message never contains the submitted value.
 */
final class InvalidWarehouse extends \DomainException implements InvalidInput
{
    public static function code(): self
    {
        return new self(\sprintf('Kod magazynu musi mieć od 1 do %d znaków: litery A–Z, cyfry lub „-”.', WarehouseCode::MAX_LENGTH));
    }

    public static function name(): self
    {
        return new self(\sprintf('Nazwa magazynu musi mieć od 1 do %d znaków, bez znaków sterujących.', WarehouseName::MAX_LENGTH));
    }

    public static function priority(): self
    {
        return new self(\sprintf('Priorytet musi być liczbą od 1 do %d.', Warehouse::MAX_PRIORITY));
    }

    public static function street(): self
    {
        return new self(\sprintf('Ulica i numer mogą mieć do %d znaków, bez znaków sterujących.', WarehouseContact::MAX_STREET));
    }

    public static function postalCode(): self
    {
        return new self(\sprintf('Kod pocztowy może mieć do %d znaków, bez znaków sterujących.', WarehouseContact::MAX_POSTAL_CODE));
    }

    public static function city(): self
    {
        return new self(\sprintf('Miejscowość może mieć do %d znaków, bez znaków sterujących.', WarehouseContact::MAX_CITY));
    }

    public static function contactPerson(): self
    {
        return new self(\sprintf('Osoba kontaktowa może mieć do %d znaków, bez znaków sterujących.', WarehouseContact::MAX_CONTACT_PERSON));
    }

    public static function email(): self
    {
        return new self(\sprintf('Adres e-mail musi być poprawnym adresem do %d znaków.', WarehouseContact::MAX_EMAIL));
    }

    public static function phone(): self
    {
        return new self(\sprintf('Telefon może mieć do %d znaków: cyfry, spacje oraz znaki „+”, „-”, „(” i „)”.', WarehouseContact::MAX_PHONE));
    }
}
