<?php

declare(strict_types=1);

namespace App\Content\Application\Demo;

/**
 * A demo banner as the file gives it; the photo is a file of fixtures/images, the seed stores it and makes the banner
 * active (unless the file says otherwise), without a window of display unless the file gives `startsInDays` and `days`.
 */
final readonly class DemoBanner
{
    public function __construct(
        public string $imageFile,
        public string $imageAlt,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public bool $active = true,
        public ?int $startsInDays = null,
        public ?int $days = null,
    ) {
    }
}
