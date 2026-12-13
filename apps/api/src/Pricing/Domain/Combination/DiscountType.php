<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Combination;

/**
 * The kinds of discount that combine or not (decision R5): a catalog promotion, an automatic discount of a cart
 * promotion, a discount code and the free delivery of a cart promotion.
 */
enum DiscountType: string
{
    case Catalog = 'catalog';
    case Cart = 'cart';
    case Code = 'code';
    case FreeDelivery = 'free_delivery';
}
