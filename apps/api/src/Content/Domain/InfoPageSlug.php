<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * The fixed set of the information pages of the store; its routes, icons and link cards stay in the code of the store,
 * so pages are neither added nor removed.
 */
enum InfoPageSlug: string
{
    case Contact = 'kontakt';
    case DeliveryAndPayments = 'dostawa-i-platnosci';
    case ReturnsAndComplaints = 'zwroty-i-reklamacje';
    case Terms = 'regulamin';
    case AboutDemo = 'o-demo';
    case PrivacyPolicy = 'polityka-prywatnosci';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $slug): string => $slug->value, self::cases());
    }
}
