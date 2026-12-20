<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

final readonly class BackofficeCustomerContactResponse
{
    public function __construct(
        public string $email,
        public string $fullName,
        public string $phone,
    ) {
    }
}
