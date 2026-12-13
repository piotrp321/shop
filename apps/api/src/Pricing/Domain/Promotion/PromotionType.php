<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

/**
 * A catalog promotion lowers the price of variants (decision R1); a cart promotion gives an automatic discount or the
 * free delivery to an order from its minimum value (R4).
 */
enum PromotionType: string
{
    case Catalog = 'catalog';
    case Cart = 'cart';
}
