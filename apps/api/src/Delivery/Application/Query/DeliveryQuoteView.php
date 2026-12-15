<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * The answer to QuoteDelivery (W2).
 */
final readonly class DeliveryQuoteView
{
    /**
     * @param list<DeliveryOptionView> $options the active methods, by position, then by name
     */
    public function __construct(public array $options)
    {
    }
}
