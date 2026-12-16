<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * A page of the staff accounts with their roles.
 */
final readonly class StaffAccountViewPage
{
    /**
     * @param list<StaffAccountView> $items
     */
    public function __construct(
        public array $items,
        public int $total,
    ) {
    }
}
