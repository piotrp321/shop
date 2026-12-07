<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * A staff member changes the name and the priority of a warehouse they saw at expectedVersion. The code never changes.
 */
final readonly class ChangeWarehouse
{
    public function __construct(
        public string $id,
        public string $name,
        public int $priority,
        public int $expectedVersion,
    ) {
    }
}
