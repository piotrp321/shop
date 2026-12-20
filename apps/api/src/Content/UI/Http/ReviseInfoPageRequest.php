<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/pages/{slug}. Strict types; every key is required (RequiredKeysBody), also the ones that may be null. The types are
 * checked here, the values by the domain (ContentGateway).
 */
final readonly class ReviseInfoPageRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::TITLE),
            new Assert\Type('string', message: ContentBodyRules::TITLE),
        ])]
        public mixed $title,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::LEAD),
            new Assert\Type('string', message: ContentBodyRules::LEAD),
        ])]
        public mixed $lead,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::SECTIONS),
            new Assert\Callback(ContentBodyRules::SECTION_LIST),
        ])]
        public mixed $sections,

        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
