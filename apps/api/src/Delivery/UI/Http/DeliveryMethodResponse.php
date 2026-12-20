<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\DeliveryMethodView;

final readonly class DeliveryMethodResponse
{
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public int $priceGross,
        public ?int $freeFromGross,
        public bool $active,
        public int $position,
        public ?string $trackingUrlTemplate,
        public int $version,
        public string $kind,
    ) {
    }

    public static function of(DeliveryMethodView $method): self
    {
        return new self(
            $method->id,
            $method->name,
            $method->description,
            $method->priceGross,
            $method->freeFromGross,
            $method->active,
            $method->position,
            $method->trackingUrlTemplate,
            $method->version,
            $method->kind,
        );
    }
}
