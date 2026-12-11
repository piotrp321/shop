<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A section of the home page, as the store shows it: the products of the section are read from the catalog endpoints by the store.', required: ['id', 'kind', 'title', 'categoryId'])]
final readonly class HomeSectionPublicResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'What the section shows: the newest products, the products on promotion or the products of the category.', enum: ['new', 'promotions', 'category'], example: 'new')]
        public string $kind,
        #[OA\Property(example: 'Nowości')]
        public string $title,
        #[OA\Property(description: 'The category of a `category` section; null for the other kinds.', format: 'uuid', nullable: true)]
        public ?string $categoryId,
    ) {
    }

    public static function of(HomeSectionView $section): self
    {
        return new self($section->id, $section->kind, $section->title, $section->categoryId);
    }
}
