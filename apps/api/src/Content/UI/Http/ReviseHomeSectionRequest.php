<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Domain\HomeSectionContent;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/home-sections/{id}. Strict types; every key is required (RequiredKeysBody), also the ones that may be null. The types are
 * checked here, the values by the domain (ContentGateway).
 */
#[OA\Schema(description: 'A section of the home page as it should be.', required: ['kind', 'title', 'categoryId', 'position', 'active', 'version'])]
final readonly class ReviseHomeSectionRequest
{
    public function __construct(
        #[OA\Property(type: 'string', enum: ['new', 'promotions', 'category'], description: 'What the section shows: the newest products, the products on promotion or the products of the category.', example: 'new')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::KIND),
            new Assert\Type('string', message: ContentBodyRules::KIND),
        ])]
        public mixed $kind,

        #[OA\Property(type: 'string', description: 'The heading of the section: 1 to 80 characters once trimmed, without control characters.', maxLength: HomeSectionContent::TITLE_MAX, example: 'Nowości')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::TITLE),
            new Assert\Type('string', message: ContentBodyRules::TITLE),
        ])]
        public mixed $title,

        #[OA\Property(type: 'string', format: 'uuid', description: 'The category of a `category` section, which must exist (422 otherwise); null for the other kinds.', nullable: true)]
        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::CATEGORY_TYPE),
        ])]
        public mixed $categoryId,

        #[OA\Property(type: 'integer', description: 'Ascending position among the sections (0 to 999); one position is ordered by creation.', maximum: 999, minimum: 0, example: 0)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::POSITION),
            new Assert\Type('integer', message: ContentBodyRules::POSITION),
        ])]
        public mixed $position,

        #[OA\Property(type: 'boolean', description: 'An inactive section is not shown.', example: true)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::ACTIVE),
            new Assert\Type('bool', message: ContentBodyRules::ACTIVE),
        ])]
        public mixed $active,

        #[OA\Property(type: 'integer', description: 'The version of the section the change is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
