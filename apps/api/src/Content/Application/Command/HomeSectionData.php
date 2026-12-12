<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class HomeSectionData
{
    public function __construct(
        public string $kind,
        public string $title,
        public ?string $categoryId,
        public int $position,
        public bool $active,
    ) {
    }
}
