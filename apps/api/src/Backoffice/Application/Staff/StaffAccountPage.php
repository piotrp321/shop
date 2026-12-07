<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

final readonly class StaffAccountPage
{
    /**
     * @param list<StaffAccount> $items
     * @param int                $total the accounts matching the search
     */
    public function __construct(
        public array $items,
        public int $total,
    ) {
    }
}
