<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;

final readonly class MeResponse
{
    public function __construct(
        public string $id,
        public string $email,
        public string $name,
    ) {
    }

    public static function of(AuthenticatedCustomer $customer): self
    {
        return new self($customer->id(), $customer->email(), $customer->name());
    }
}
