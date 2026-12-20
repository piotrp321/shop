<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeProductView;
use App\Content\Application\Query\HomeSectionView;

final readonly class HomeSectionPublicResponse
{
    /**
     * @param list<HomeProductView>|null $products
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $title,
        public ?string $categoryId,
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
