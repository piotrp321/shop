<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeBannerView;

final readonly class HomeBannerResponse
{
    public function __construct(
        public string $id,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public BannerImageResponse $image,
    ) {
    }

    public static function of(HomeBannerView $banner): self
    {
        return new self($banner->id, $banner->eyebrow, $banner->title, $banner->text, $banner->linkPath, $banner->linkLabel, BannerImageResponse::of($banner->image));
    }
}
