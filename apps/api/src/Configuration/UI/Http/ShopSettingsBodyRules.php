<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Configuration\Domain\InvalidShopSettings;
use App\Configuration\Domain\SellerDetails;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The rules of the body of a revision of the settings, each field with at most one Polish violation: the types here,
 * the values by the rules of SellerDetails (applied, not copied), whose message is shown at the field.
 */
final class ShopSettingsBodyRules
{
    public const string SELLER_NAME = 'Nazwa sprzedawcy jest wymagana.';
    public const string SELLER_NIP = 'NIP musi mieć 10 cyfr i poprawną sumę kontrolną.';
    public const string SELLER_STREET = 'Ulica jest wymagana.';
    public const string SELLER_POSTAL_CODE = 'Kod pocztowy musi mieć format 00-000.';
    public const string SELLER_CITY = 'Miejscowość jest wymagana.';
    public const string KSEF_ENABLED = 'Wskaż, czy dokumenty idą do KSeF.';
    public const string KSEF_SIMULATE_REJECTIONS = 'Wskaż, czy KSeF ma odrzucać dokumenty.';
    public const string VERSION = 'Wersja ustawień jest wymagana.';
    public const string VERSION_VALUE = 'Wersja ustawień musi być liczbą całkowitą od 1.';

    /** The value rules of the fields, run once the type of the value is right. */
    public const array SELLER_NAME_VALUE = [self::class, 'sellerName'];
    public const array SELLER_NIP_VALUE = [self::class, 'sellerNip'];
    public const array SELLER_STREET_VALUE = [self::class, 'sellerStreet'];
    public const array SELLER_POSTAL_CODE_VALUE = [self::class, 'sellerPostalCode'];
    public const array SELLER_CITY_VALUE = [self::class, 'sellerCity'];

    public static function sellerName(mixed $value, ExecutionContextInterface $context): void
    {
        self::apply($value, $context, SellerDetails::nameOf(...));
    }

    public static function sellerNip(mixed $value, ExecutionContextInterface $context): void
    {
        self::apply($value, $context, SellerDetails::nipOf(...));
    }

    public static function sellerStreet(mixed $value, ExecutionContextInterface $context): void
    {
        self::apply($value, $context, SellerDetails::streetOf(...));
    }

    public static function sellerPostalCode(mixed $value, ExecutionContextInterface $context): void
    {
        self::apply($value, $context, SellerDetails::postalCodeOf(...));
    }

    public static function sellerCity(mixed $value, ExecutionContextInterface $context): void
    {
        self::apply($value, $context, SellerDetails::cityOf(...));
    }

    /**
     * @param \Closure(string): string $rule the rule of the field; its refusal is the violation at the field
     */
    private static function apply(mixed $value, ExecutionContextInterface $context, \Closure $rule): void
    {
        if (!\is_string($value)) {
            return;
        }
        try {
            $rule($value);
        } catch (InvalidShopSettings $refused) {
            $context->buildViolation($refused->getMessage())->addViolation();
        }
    }
}
