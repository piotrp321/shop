<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

/**
 * What the home page of the store shows: the visible banners, the active sections and the featured categories, each in
 * its order.
 */
final readonly class HomeView
{
    /**
     * @param list<HomeBannerView>                 $banners
     * @param list<HomeSectionView>                $sections
     * @param list<string>                         $featuredCategoryIds
     * @param array<string, list<HomeProductView>> $products            the products of the sections that carry their own (promotions), by section id
     */
    public function __construct(public array $banners, public array $sections, public array $featuredCategoryIds, public array $products = [])
    {
    }
}
