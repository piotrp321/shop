<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;
use App\Content\Application\Query\HomeView;

final readonly class HomeResponse
{
    /**
     * @param list<HomeBannerResponse>        $banners
     * @param list<HomeSectionPublicResponse> $sections
     * @param list<string>                    $featuredCategoryIds
     */
    public function __construct(
        public array $banners,
        public array $sections,
        public array $featuredCategoryIds,
    ) {
    }

    public static function of(HomeView $home): self
    {
        return new self(
            array_map(HomeBannerResponse::of(...), $home->banners),
            array_map(static fn (HomeSectionView $section): HomeSectionPublicResponse => HomeSectionPublicResponse::of($section, $home->products[$section->id] ?? null), $home->sections),
            $home->featuredCategoryIds,
        );
    }
}
