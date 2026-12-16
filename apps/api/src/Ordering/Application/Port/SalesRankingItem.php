<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * A product or a category of the ranking of the report: its current name (null for one the catalog no longer has) and
 * what it sold in the period.
 */
final readonly class SalesRankingItem
{
    public function __construct(
        public string $id,
        public ?string $name,
        public int $quantity,
        public int $net,
        public int $gross,
    ) {
    }
}
