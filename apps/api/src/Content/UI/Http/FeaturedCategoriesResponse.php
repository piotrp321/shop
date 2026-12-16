<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\FeaturedCategoriesView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The featured categories of the home page in their order.', required: ['categoryIds', 'version'])]
final readonly class FeaturedCategoriesResponse
{
    /**
     * @param list<string> $categoryIds
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'))]
        public array $categoryIds,
        #[OA\Property(description: 'Version of the list, for the optimistic locking of changes; 0 until the first list is saved.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(FeaturedCategoriesView $categories): self
    {
        return new self($categories->categoryIds, $categories->version);
    }
}
