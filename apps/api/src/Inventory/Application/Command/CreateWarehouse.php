<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * A staff member creates a warehouse. The id is chosen by the caller, so the response can name it.
 */
final readonly class CreateWarehouse
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public int $priority,
    ) {
    }
}
