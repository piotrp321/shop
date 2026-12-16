<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Application\Query\AddressView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The saved addresses of the customer, the default first, then the oldest first; at most 20.', required: ['items'])]
final readonly class AddressBookResponse
{
    /**
     * @param list<AddressResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AddressResponse::class)))]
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
