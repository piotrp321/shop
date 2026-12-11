<?php

declare(strict_types=1);

namespace App\Customer\Application\Command;

final readonly class ChangeAddress
{
    public function __construct(public string $customerId, public string $addressId, public AddressFields $fields)
    {
    }
}
