<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * Removes every review and every rating of the products (the demo data: the reviews belong to the orders, which the seed
 * of the orders removes).
 */
interface ReviewsReset
{
    public function reset(): void;
}
