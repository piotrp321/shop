<?php

declare(strict_types=1);

namespace App\Catalog\Application\ProductPage;

/**
 * The promotion of a variant: its end (the period is [start, end)) and its Omnibus price in grosze (null when the
 * variant had no price before the start).
 */
final readonly class ProductPagePromotion
{
    public function __construct(public \DateTimeImmutable $endsAt, public ?int $lowestPriorGross)
    {
    }
}
