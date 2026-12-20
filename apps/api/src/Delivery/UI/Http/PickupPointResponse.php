<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\PickupPointView;

final readonly class PickupPointResponse
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $openingHours,
    ) {
    }

    public static function of(PickupPointView $v): self
    {
        return new self($v->id, $v->code, $v->name, $v->street, $v->postalCode, $v->city, $v->openingHours);
    }
}
