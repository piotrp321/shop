<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * An active method with what Pricing quotes from (its price and threshold) and what an order copies of it (the name
 * and the tracking template). Amounts in grosze.
 */
final readonly class DeliveryOptionView
{
    /**
     * @param string      $description         empty without a description
     * @param string|null $trackingUrlTemplate null without a template; never shown in the store
     * @param int|null    $freeFromGross       null without a threshold
     */
    public function __construct(
        public string $methodId,
        public string $name,
        public string $description,
        public ?string $trackingUrlTemplate,
        public int $priceGross,
        public ?int $freeFromGross,
        public string $kind = 'courier',
    ) {
    }
}
