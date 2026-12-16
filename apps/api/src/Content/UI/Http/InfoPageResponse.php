<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\InfoPageView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'An information page of the store, as the panel sees it.', required: ['slug', 'title', 'lead', 'sections', 'updatedAt', 'version'])]
final readonly class InfoPageResponse
{
    /**
     * @param list<InfoPageSectionResponse> $sections
     */
    public function __construct(
        #[OA\Property(description: 'The fixed address of the page.', enum: ['kontakt', 'dostawa-i-platnosci', 'zwroty-i-reklamacje', 'regulamin', 'o-demo', 'polityka-prywatnosci'], example: 'kontakt')]
        public string $slug,
        #[OA\Property(example: 'Kontakt')]
        public string $title,
        #[OA\Property(description: 'The introduction; empty without one.')]
        public string $lead,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: InfoPageSectionResponse::class)))]
        public array $sections,
        #[OA\Property(type: 'string', format: 'date-time', example: '2026-12-11T12:00:00Z')]
        public string $updatedAt,
        #[OA\Property(description: 'Version of the page, for the optimistic locking of changes.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(InfoPageView $page): self
    {
        return new self(
            $page->slug,
            $page->title,
            $page->lead,
            array_map(static fn (array $section): InfoPageSectionResponse => new InfoPageSectionResponse($section['heading'], $section['body']), $page->sections),
            Moment::format($page->updatedAt) ?? '',
            $page->version,
        );
    }
}
