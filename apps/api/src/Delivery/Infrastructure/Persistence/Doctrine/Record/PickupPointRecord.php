<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\ORM\Mapping as ORM;

/**
 * A demonstration pickup point (docs/features/checkout-delivery/spec.md, D6): only the schema; the seed writes the
 * rows (DbalPickupPoints) and the checkout reads them (D7). A few thousand rows: the search scans them, no index.
 */
#[ORM\Entity]
#[ORM\Table(name: 'delivery_pickup_point')]
#[ORM\UniqueConstraint(name: 'delivery_pickup_point_code_key', columns: ['code'])]
class PickupPointRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
        #[ORM\Column(length: 20)]
        public readonly string $code,
        #[ORM\Column(length: 100)]
        public readonly string $name,
        #[ORM\Column(length: 100)]
        public readonly string $street,
        #[ORM\Column(length: 6)]
        public readonly string $postalCode,
        #[ORM\Column(length: 60)]
        public readonly string $city,
        #[ORM\Column(length: 100)]
        public readonly string $openingHours,
    ) {
    }
}
