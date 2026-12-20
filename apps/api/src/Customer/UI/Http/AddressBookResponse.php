<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Query\AddressView;

final readonly class AddressBookResponse
{
    /**
     * @param list<AddressResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }

    /**
     * @param list<AddressView> $views
     */
    public static function of(array $views): self
    {
        return new self(array_map(AddressResponse::of(...), $views));
    }
}
