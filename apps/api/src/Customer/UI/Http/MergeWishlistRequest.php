<?php

declare(strict_types=1);

namespace App\Customer\UI\Http;

use App\Customer\Domain\Wishlist;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/me/wishlist/merge: the list of a guest. The values are taken as JSON gives them and never cast.
 */
#[OA\Schema(description: 'The favourite products of a guest, to join the list of the customer.', required: ['productIds'])]
final readonly class MergeWishlistRequest
{
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: Wishlist::LIMIT, description: 'Product ids (UUID), at most 500.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Lista produktów jest wymagana.'),
            new Assert\Type('array', message: 'Lista produktów jest wymagana.'),
            new Assert\Count(max: Wishlist::LIMIT, maxMessage: 'Lista może mieć najwyżej 500 produktów.'),
            new Assert\All([
                new Assert\Type('string', message: 'Identyfikator produktu jest nieprawidłowy.'),
                new Assert\Uuid(message: 'Identyfikator produktu jest nieprawidłowy.'),
            ]),
        ])]
        public mixed $productIds = null,
    ) {
    }
}
