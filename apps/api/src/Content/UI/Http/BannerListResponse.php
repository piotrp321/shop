<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\BannerView;

final readonly class BannerListResponse
{
    /**
     * @param list<BannerResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }

    /**
     * @param list<BannerView> $banners
     */
    public static function of(array $banners): self
    {
        return new self(array_map(BannerResponse::of(...), $banners));
    }
}
