<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

use App\Content\Application\Port\BannerImages;
use App\Content\Application\Port\Clock;
use App\Content\Application\Port\PromotedProducts;
use App\Content\Domain\Banner;
use App\Content\Domain\BannerRepository;
use App\Content\Domain\ContentNotFound;
use App\Content\Domain\FeaturedCategoriesRepository;
use App\Content\Domain\HomeSection;
use App\Content\Domain\HomeSectionKind;
use App\Content\Domain\HomeSectionRepository;
use App\Content\Domain\InfoPageRepository;
use App\Content\Domain\InfoPageSlug;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every read of the editable content, for the panel and for the store, on query.bus. The tables are tiny (at most 10
 * banners, 8 sections, 12 featured categories and the 6 pages), so each read takes the whole table.
 */
final readonly class ContentQueries
{
    /** The products of a section of the home page (the store shows one row of them). */
    private const int PRODUCTS_PER_SECTION = 8;

    public function __construct(
        private BannerRepository $banners,
        private HomeSectionRepository $sections,
        private FeaturedCategoriesRepository $featured,
        private InfoPageRepository $pages,
        private BannerImages $images,
        private Clock $clock,
        private PromotedProducts $promoted,
    ) {
    }

    /**
     * @return list<BannerView>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function listBanners(ListBanners $query): array
    {
        return array_map($this->bannerView(...), $this->banners->all());
    }

    /**
     * @throws ContentNotFound
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function getBanner(GetBanner $query): BannerView
    {
        return $this->bannerView($this->banners->find($query->id) ?? throw ContentNotFound::banner());
    }

    /**
     * @return list<HomeSectionView>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function listHomeSections(ListHomeSections $query): array
    {
        return array_map(HomeSectionView::of(...), $this->sections->all());
    }

    /**
     * @throws ContentNotFound
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function getHomeSection(GetHomeSection $query): HomeSectionView
    {
        return HomeSectionView::of($this->sections->find($query->id) ?? throw ContentNotFound::section());
    }

    #[AsMessageHandler(bus: 'query.bus')]
    public function getFeaturedCategories(GetFeaturedCategories $query): FeaturedCategoriesView
    {
        $list = $this->featured->get();

        return new FeaturedCategoriesView($list->categoryIds(), $list->version());
    }

    /**
     * @return list<InfoPageView>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function listInfoPages(ListInfoPages $query): array
    {
        return array_map(InfoPageView::of(...), $this->pages->all());
    }

    /**
     * @throws ContentNotFound also for a slug that is none of the pages
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function getInfoPage(GetInfoPage $query): InfoPageView
    {
        $slug = InfoPageSlug::tryFrom($query->slug) ?? throw ContentNotFound::page();

        return InfoPageView::of($this->pages->find($slug) ?? throw ContentNotFound::page());
    }

    /**
     * The home page: the banners that are active and whose window covers now, the active sections and the featured
     * categories. A section of a category is returned as stored; the store skips one whose category is gone. A section of
     * promotions carries its products (the published ones of the promotions active now, the newest promotion first).
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function getHome(GetHome $query): HomeView
    {
        $now = $this->clock->now();
        $banners = [];
        foreach ($this->banners->all() as $banner) {
            if ($banner->isVisibleAt($now)) {
                $content = $banner->content();
                $banners[] = new HomeBannerView(
                    $banner->id(),
                    $content->eyebrow,
                    $content->title,
                    $content->text,
                    $content->linkPath,
                    $content->linkLabel,
                    $this->images->banner($content->imageKey, $content->imageAlt),
                );
            }
        }
        $sections = array_map(
            HomeSectionView::of(...),
            array_values(array_filter($this->sections->all(), static fn (HomeSection $section): bool => $section->content()->active)),
        );

        // One read serves every section of promotions; a home page without one does not touch Pricing or Catalog.
        $products = [];
        $promotions = array_values(array_filter($sections, static fn (HomeSectionView $section): bool => HomeSectionKind::Promotions->value === $section->kind));
        if ([] !== $promotions) {
            $onPromotion = $this->promoted->now(self::PRODUCTS_PER_SECTION);
            foreach ($promotions as $section) {
                $products[$section->id] = $onPromotion;
            }
        }

        return new HomeView($banners, $sections, $this->featured->get()->categoryIds(), $products);
    }

    private function bannerView(Banner $banner): BannerView
    {
        return BannerView::of($banner, $this->images->thumbnail($banner->content()->imageKey, $banner->content()->imageAlt), $this->clock->now());
    }
}
