<?php

declare(strict_types=1);

namespace App\Customer\Application\Query;

final readonly class ListAddresses
{
    public function __construct(public string $customerId)
    {
    }
}
