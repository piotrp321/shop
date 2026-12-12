<?php

declare(strict_types=1);

namespace App\Customer\Application\Command;

final readonly class MergeWishlist
{
    /**
     * @param list<string> $productIds the list of the guest
     */
    public function __construct(public string $customerId, public array $productIds)
    {
    }
}
