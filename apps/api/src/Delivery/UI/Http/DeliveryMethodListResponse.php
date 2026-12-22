<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\DeliveryMethodView;

final readonly class DeliveryMethodListResponse
{
    /**
     * @param list<DeliveryMethodResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }

    /**
     * @param list<DeliveryMethodView> $methods
     */
    public static function of(array $methods): self
    {
        return new self(array_map(DeliveryMethodResponse::of(...), $methods));
    }
}
