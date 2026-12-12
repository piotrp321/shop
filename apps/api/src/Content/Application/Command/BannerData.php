<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

/**
 * The values of a banner as a request or the seed gives them, before the rules of BannerContent.
 */
final readonly class BannerData
{
    public function __construct(
        public int $position,
        public string $imageKey,
        public string $imageAlt,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public bool $active,
        public ?\DateTimeImmutable $visibleFrom,
        public ?\DateTimeImmutable $visibleUntil,
    ) {
    }
}
