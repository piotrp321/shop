<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Domain\FeaturedCategories;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/featured-categories. Strict types; every key is required (RequiredKeysBody), also the ones that may be null. The types are
 * checked here, the values by the domain (ContentGateway).
 */
#[OA\Schema(description: 'The list of the featured categories as it should be.', required: ['categoryIds', 'version'])]
final readonly class FeaturedCategoriesRequest
{
    public function __construct(
        #[OA\Property(type: 'array', description: 'The featured categories in their order: up to 12 ids of existing categories (422 at the wrong one), each once, lower-case. An empty list shows none.', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: FeaturedCategories::MAX)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::CATEGORY_IDS),
            new Assert\Callback(ContentBodyRules::CATEGORY_LIST),
        ])]
        public mixed $categoryIds,

        #[OA\Property(type: 'integer', description: 'The version of the list the change is based on.', minimum: 0, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
