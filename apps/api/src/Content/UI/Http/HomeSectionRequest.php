<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/content/home-sections. Strict types; every key is required (RequiredKeysBody), also the ones that may be null. The types are
 * checked here, the values by the domain (ContentGateway).
 */
final readonly class HomeSectionRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::KIND),
            new Assert\Type('string', message: ContentBodyRules::KIND),
        ])]
        public mixed $kind,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::TITLE),
            new Assert\Type('string', message: ContentBodyRules::TITLE),
        ])]
        public mixed $title,

        #[Assert\Sequentially([
            new Assert\Type('string', message: ContentBodyRules::CATEGORY_TYPE),
        ])]
        public mixed $categoryId,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::POSITION),
            new Assert\Type('integer', message: ContentBodyRules::POSITION),
        ])]
        public mixed $position,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::ACTIVE),
            new Assert\Type('bool', message: ContentBodyRules::ACTIVE),
        ])]
        public mixed $active,
    ) {
    }
}
