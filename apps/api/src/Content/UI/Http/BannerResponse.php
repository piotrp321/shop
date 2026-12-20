<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\BannerView;

final readonly class BannerResponse
{
    public function __construct(
        public string $id,
        public int $position,
        public string $imageKey,
        public string $imageAlt,
        public BannerImageResponse $image,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public bool $active,
        public string $display,
        public ?string $visibleFrom,
        public ?string $visibleUntil,
        public int $version,
    ) {
    }

    public static function of(BannerView $banner): self
    {
        return new self(
            $banner->id,
            $banner->position,
            $banner->imageKey,
            $banner->imageAlt,
            BannerImageResponse::of($banner->image),
            $banner->eyebrow,
            $banner->title,
            $banner->text,
            $banner->linkPath,
            $banner->linkLabel,
            $banner->active,
            $banner->display->value,
            Moment::format($banner->visibleFrom),
            Moment::format($banner->visibleUntil),
            $banner->version,
        );
    }
}
