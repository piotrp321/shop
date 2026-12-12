<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeProductView;
use App\Content\Application\Query\HomeSectionView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A section of the home page, as the store shows it: a section of promotions carries its products, the products of the other kinds are read from the catalog endpoints by the store.', required: ['id', 'kind', 'title', 'categoryId', 'products'])]
final readonly class HomeSectionPublicResponse
{
    /**
     * @param list<HomeProductView>|null $products
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(description: 'What the section shows: the newest products, the products on promotion or the products of the category.', enum: ['new', 'promotions', 'category'], example: 'new')]
        public string $kind,
        #[OA\Property(example: 'Nowości')]
        public string $title,
        #[OA\Property(description: 'The category of a `category` section; null for the other kinds.', format: 'uuid', nullable: true)]
        public ?string $categoryId,
        #[OA\Property(description: 'The tiles of the published products in a promotion active now, the newest promotion first, at most 8 (empty without any); null for a section of the other kinds. The same shape as a row of the listing; the prices come from the offers endpoint.', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProductListItem'), nullable: true)]
        public ?array $products,
    ) {
    }

    /**
     * @param list<HomeProductView>|null $products
     */
    public static function of(HomeSectionView $section, ?array $products): self
    {
        return new self($section->id, $section->kind, $section->title, $section->categoryId, $products);
    }
}
