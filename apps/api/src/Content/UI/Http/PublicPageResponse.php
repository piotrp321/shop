<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\InfoPageView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'An information page of the store.', required: ['slug', 'title', 'lead', 'sections', 'updatedAt'])]
final readonly class PublicPageResponse
{
    /**
     * @param list<InfoPageSectionResponse> $sections
     */
    public function __construct(
        #[OA\Property(example: 'kontakt')]
        public string $slug,
        #[OA\Property(example: 'Kontakt')]
        public string $title,
        #[OA\Property(description: 'The introduction; empty without one.')]
        public string $lead,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: InfoPageSectionResponse::class)))]
        public array $sections,
        #[OA\Property(type: 'string', format: 'date-time', example: '2026-12-11T12:00:00Z')]
        public string $updatedAt,
    ) {
    }

    public static function of(InfoPageView $page): self
    {
        $response = InfoPageResponse::of($page);

        return new self($response->slug, $response->title, $response->lead, $response->sections, $response->updatedAt);
    }
}
