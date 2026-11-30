<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductSearchStatus;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Whether the search index, which the product list of the panel reads, holds the product at the given version.', required: ['indexed'])]
final readonly class ProductSearchStatusResponse
{
    public function __construct(
        #[OA\Property(description: 'The index holds the product at the given version or a later one, so a search sees that change and the list shows it. False until then.')]
        public bool $indexed,
    ) {
    }

    public static function of(ProductSearchStatus $status): self
    {
        return new self($status->indexed);
    }
}
