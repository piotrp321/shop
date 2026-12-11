<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\PickupPointView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A pickup point.', required: ['id', 'code', 'name', 'street', 'postalCode', 'city', 'openingHours'])]
final readonly class PickupPointResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(example: 'WAW001')]
        public string $code,
        #[OA\Property(example: 'Automat paczkowy WAW001')]
        public string $name,
        #[OA\Property(example: 'ul. Długa 5')]
        public string $street,
        #[OA\Property(example: '00-950')]
        public string $postalCode,
        #[OA\Property(example: 'Warszawa')]
        public string $city,
        #[OA\Property(example: 'całodobowo')]
        public string $openingHours,
    ) {
    }

    public static function of(PickupPointView $v): self
    {
        return new self($v->id, $v->code, $v->name, $v->street, $v->postalCode, $v->city, $v->openingHours);
    }
}
