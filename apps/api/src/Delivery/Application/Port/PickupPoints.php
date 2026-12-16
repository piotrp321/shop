<?php

declare(strict_types=1);

namespace App\Delivery\Application\Port;

use App\Delivery\Application\Demo\DemoPickupPoint;
use App\Delivery\Application\Query\PickupPointView;

/**
 * The demonstration pickup points (D6): read by the checkout, written only by the demo seed.
 */
interface PickupPoints
{
    /**
     * @param string $prefix trimmed, MIN_LENGTH to MAX_LENGTH characters
     *
     * @return list<PickupPointView> by city, then code
     */
    public function search(string $prefix, int $limit): array;

    public function get(string $id): ?PickupPointView;

    /**
     * Replaces every point with these.
     *
     * @param list<DemoPickupPoint> $points
     */
    public function replace(array $points): void;
}
