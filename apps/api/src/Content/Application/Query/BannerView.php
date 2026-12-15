<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

use App\Content\Domain\Banner;
use App\Content\Domain\BannerDisplay;

/**
 * A banner as the panel sees it, with the preview of its photo and what the store does with it at the moment of the read.
 */
final readonly class BannerView
{
    public function __construct(
        public string $id,
        public int $position,
        public string $imageKey,
        public string $imageAlt,
        public ImageData $image,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public bool $active,
        public BannerDisplay $display,
        public ?\DateTimeImmutable $visibleFrom,
        public ?\DateTimeImmutable $visibleUntil,
        public int $version,
    ) {
    }

    public static function of(Banner $banner, ImageData $image, \DateTimeImmutable $now): self
    {
        $content = $banner->content();

        return new self(
            $banner->id(),
            $content->position,
            $content->imageKey,
            $content->imageAlt,
            $image,
            $content->eyebrow,
            $content->title,
            $content->text,
            $content->linkPath,
            $content->linkLabel,
            $content->active,
            $banner->displayAt($now),
            $content->visibleFrom,
            $content->visibleUntil,
            $banner->version(),
        );
    }
}
