<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The seller as the settings of the shop gave it at the issue, copied onto the document.
 */
final readonly class Seller
{
    public function __construct(
        public string $name,
        public string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
    ) {
    }
}
