<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

use App\Content\Domain\HomeSection;

final readonly class HomeSectionView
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

    public static function of(HomeSection $section): self
    {
        $content = $section->content();

        return new self($section->id(), $content->kind->value, $content->title, $content->categoryId, $content->position, $content->active, $section->version());
    }
}
