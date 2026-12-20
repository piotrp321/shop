<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;

final readonly class HomeSectionResponse
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $title,
        public ?string $categoryId,
        public int $position,
        public bool $active,
        public int $version,
    ) {
    }

    public static function of(HomeSectionView $section): self
    {
        return new self($section->id, $section->kind, $section->title, $section->categoryId, $section->position, $section->active, $section->version);
    }
}
