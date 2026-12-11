<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A section of the home page, as the panel sees it.', required: ['id', 'kind', 'title', 'categoryId', 'position', 'active', 'version'])]
final readonly class HomeSectionResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'What the section shows.', enum: ['new', 'promotions', 'category'], example: 'new')]
        public string $kind,
        #[OA\Property(example: 'Nowości')]
        public string $title,
        #[OA\Property(description: 'The category of a `category` section; null for the other kinds.', format: 'uuid', nullable: true)]
        public ?string $categoryId,
        #[OA\Property(description: 'Ascending position among the sections.', example: 0)]
        public int $position,
        #[OA\Property(example: true)]
        public bool $active,
        #[OA\Property(description: 'Version of the section, for the optimistic locking of changes.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(HomeSectionView $section): self
    {
        return new self($section->id, $section->kind, $section->title, $section->categoryId, $section->position, $section->active, $section->version);
    }
}
