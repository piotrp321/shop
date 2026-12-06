<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

/**
 * A staff member adds an internal note to an order (docs/features/admin-tools/spec.md, N1).
 */
final readonly class AddOrderNote
{
    /**
     * @param string $staffId the `sub` of the backoffice token
     */
    public function __construct(
        public string $orderId,
        public string $text,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
