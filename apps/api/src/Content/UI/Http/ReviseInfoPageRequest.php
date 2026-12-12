<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Domain\InfoPageContent;
use App\Content\Domain\PageSection;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/admin/content/pages/{slug}. Strict types; every key is required (RequiredKeysBody), also the ones that may be null. The types are
 * checked here, the values by the domain (ContentGateway).
 */
#[OA\Schema(description: 'An information page as it should be.', required: ['title', 'lead', 'sections', 'version'])]
final readonly class ReviseInfoPageRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'The title of the page: 1 to 120 characters once trimmed, without control characters.', maxLength: InfoPageContent::TITLE_MAX, example: 'Dostawa i płatności')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::TITLE),
            new Assert\Type('string', message: ContentBodyRules::TITLE),
        ])]
        public mixed $title,

        #[OA\Property(type: 'string', description: 'The introduction under the title: up to 400 characters once trimmed, line breaks allowed. An empty text: none.', maxLength: InfoPageContent::LEAD_MAX, example: 'Wybierz sposób dostawy i płatności.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::LEAD),
            new Assert\Type('string', message: ContentBodyRules::LEAD),
        ])]
        public mixed $lead,

        #[OA\Property(type: 'array', description: 'Up to 20 sections, each a heading (1 to 120 characters) and a body (up to 4000 characters, paragraphs separated by a blank line, plain text).', items: new OA\Items(type: 'object', required: ['heading', 'body'], properties: [new OA\Property(property: 'heading', type: 'string', maxLength: PageSection::HEADING_MAX), new OA\Property(property: 'body', type: 'string', maxLength: PageSection::BODY_MAX)]), maxItems: InfoPageContent::MAX_SECTIONS)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::SECTIONS),
            new Assert\Callback(ContentBodyRules::SECTION_LIST),
        ])]
        public mixed $sections,

        #[OA\Property(type: 'integer', description: 'The version of the page the change is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: ContentBodyRules::VERSION),
            new Assert\Type('integer', message: ContentBodyRules::VERSION),
            new Assert\Callback(ContentBodyRules::VERSION_RANGE),
        ])]
        public mixed $version,
    ) {
    }
}
