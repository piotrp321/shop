<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * The active delivery methods with their prices and thresholds, answered with a DeliveryQuoteView. Delivery does not
 * price a delivery: Pricing quotes the cost of each method for a cart or an order from these (docs/features/delivery/spec.md,
 * A2, W2).
 */
final readonly class QuoteDelivery
{
}
