<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A promotion breaks a rule of its own values. The field names the place of the value in a request (the HTTP layer
 * shows the message at that field); the message is Polish text for the staff member, without the value.
 */
final class InvalidPromotion extends \DomainException implements InvalidInput
{
    public const string NAME = 'name';
    public const string TYPE = 'type';
    public const string BENEFIT_KIND = 'benefitKind';
    public const string BENEFIT_VALUE = 'benefitValue';
    public const string CATEGORY_ID = 'categoryId';
    public const string MINIMUM_ORDER = 'minimumOrderGross';
    public const string STARTS_AT = 'startsAt';
    public const string ENDS_AT = 'endsAt';
    public const string VARIANT_IDS = 'variantIds';

    private function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function name(): self
    {
        return new self(self::NAME, 'Nazwa promocji musi mieć od 1 do 100 znaków, bez znaków sterujących.');
    }

    public static function percentOff(): self
    {
        return new self(self::BENEFIT_VALUE, 'Obniżka musi wynosić od 1 do 90%.');
    }

    public static function amountOff(): self
    {
        return new self(self::BENEFIT_VALUE, 'Kwota obniżki musi wynosić od 0,01 do 10 000 zł.');
    }

    public static function benefitValueForFreeDelivery(): self
    {
        return new self(self::BENEFIT_VALUE, 'Darmowa dostawa nie ma wartości obniżki.');
    }

    public static function freeDeliveryOfCatalog(): self
    {
        return new self(self::BENEFIT_KIND, 'Promocja katalogowa obniża cenę procentem albo kwotą; darmowa dostawa jest tylko w promocji koszykowej.');
    }

    public static function scopeOfCatalog(): self
    {
        return new self(self::VARIANT_IDS, 'Promocja katalogowa obejmuje wybrane warianty albo jedną kategorię, nigdy oba naraz.');
    }

    public static function scopeOfCart(): self
    {
        return new self(self::VARIANT_IDS, 'Promocja koszykowa nie ma wariantów ani kategorii.');
    }

    public static function minimumOfCatalog(): self
    {
        return new self(self::MINIMUM_ORDER, 'Promocja katalogowa nie ma minimalnej wartości zamówienia.');
    }

    public static function minimumRange(): self
    {
        return new self(self::MINIMUM_ORDER, 'Minimalna wartość zamówienia musi wynosić od 0,01 do 999 999 999,99 zł.');
    }

    public static function minimumNotAboveAmount(): self
    {
        return new self(self::MINIMUM_ORDER, 'Minimalna wartość zamówienia musi być wyższa niż kwota rabatu.');
    }

    public static function type(): self
    {
        return new self(self::TYPE, 'Rodzaj promocji musi być katalogowy albo koszykowy.');
    }

    public static function benefitKind(): self
    {
        return new self(self::BENEFIT_KIND, 'Rodzaj obniżki musi być procentowy, kwotowy albo darmową dostawą.');
    }

    public static function typeChanged(): self
    {
        return new self(self::TYPE, 'Rodzaju promocji nie można zmienić.');
    }

    public static function unknownCategory(): self
    {
        return new self(self::CATEGORY_ID, 'Wybrana kategoria nie istnieje.');
    }

    public static function endInThePast(): self
    {
        return new self(self::ENDS_AT, 'Koniec promocji musi być w przyszłości.');
    }

    public static function endNotAfterStart(): self
    {
        return new self(self::ENDS_AT, 'Koniec promocji musi być później niż jej początek.');
    }

    public static function tooLong(): self
    {
        return new self(self::ENDS_AT, 'Promocja może trwać najwyżej 90 dni.');
    }

    public static function variantCount(): self
    {
        return new self(self::VARIANT_IDS, 'Promocja musi mieć od 1 do 1000 wariantów.');
    }

    public static function repeatedVariant(): self
    {
        return new self(self::VARIANT_IDS, 'Wariant może być w promocji tylko raz.');
    }
}
