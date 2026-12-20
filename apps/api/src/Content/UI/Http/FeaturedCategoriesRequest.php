<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/featured-categories. Strict types; every key is required (RequiredKeysBody), also the ones that may be null. The types are
 * checked here, the values by the domain (ContentGateway).
 */
final readonly class FeaturedCategoriesRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::CATEGORY_IDS),
            new Assert\Callback(ContentBodyRules::CATEGORY_LIST),
        ])]
        public mixed $categoryIds,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
