<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;
use App\Content\Application\Query\HomeView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'What the home page of the store shows from the content: the banners in the window of their display, the active sections and the featured categories, each in its order.', required: ['banners', 'sections', 'featuredCategoryIds'])]
final readonly class HomeResponse
{
    /**
     * @param list<HomeBannerResponse>        $banners
     * @param list<HomeSectionPublicResponse> $sections
     * @param list<string>                    $featuredCategoryIds
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: HomeBannerResponse::class)))]
        public array $banners,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: HomeSectionPublicResponse::class)))]
        public array $sections,
        #[OA\Property(description: 'Ids of the featured categories; the names and the paths come from the category tree of the catalog.', type: 'array', items: new OA\Items(type: 'string', format: 'uuid'))]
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
