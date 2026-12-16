<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The rules and messages of the offer filters of the product lists (availability, price range, brands), shared by Catalog's
 * lists and by every export started from the panel's product list, whichever module it belongs to.
 */
final class ProductOfferFilterRules
{
    public const string AVAILABLE = 'available';
    public const string UNAVAILABLE = 'unavailable';
    public const string BAD_AVAILABILITY = 'Filtr dostępności może mieć tylko wartość available albo unavailable.';
    // Strings, not ints: the query-string denormalizer would silently cut "10.5" to 10 (and deprecate doing so).
    public const string GROSZE_PATTERN = '/^\d{1,12}\z/';
    public const string BAD_PRICE = 'Cena musi być liczbą całkowitą groszy, 0 albo więcej.';

    public static function validatePriceRange(ExecutionContextInterface $context, ?string $priceMin, ?string $priceMax): void
    {
        if (1 === preg_match(self::GROSZE_PATTERN, $priceMin ?? '') && 1 === preg_match(self::GROSZE_PATTERN, $priceMax ?? '') && (int) $priceMin > (int) $priceMax) {
            $context->buildViolation('Cena minimalna nie może być wyższa niż maksymalna.')->atPath('priceMin')->addViolation();
        }
    }
}
