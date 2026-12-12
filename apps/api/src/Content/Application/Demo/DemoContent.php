<?php

declare(strict_types=1);

namespace App\Content\Application\Demo;

use App\Content\Application\Command\InfoPageData;
use App\Content\Domain\Banner;
use App\Content\Domain\BannerContent;
use App\Content\Domain\FeaturedCategories;
use App\Content\Domain\HomeSection;
use App\Content\Domain\HomeSectionContent;
use App\Content\Domain\HomeSectionKind;
use App\Content\Domain\InfoPageContent;
use App\Content\Domain\InfoPageSlug;
use App\Content\Domain\InvalidContent;

/**
 * The demo content as the file gives it, already checked with the rules the commands apply (a photo is only a file
 * here, its key is made when it is stored), so what the seed would be refused is refused before anything is reset.
 */
final readonly class DemoContent
{
    private const string SAMPLE_KEY = 'originals/0000000000000000000000000000000000000000000000000000000000000000.jpg';
    private const string SAMPLE_CATEGORY = '00000000-0000-4000-8000-000000000000';

    /**
     * @param list<DemoBanner>            $banners
     * @param list<DemoSection>           $sections
     * @param list<string>                $featuredSlugPaths slug paths of the featured categories
     * @param array<string, InfoPageData> $pages             by slug
     * @param array<string, string>       $photoPaths        the path of every photo file named by a banner, by file name
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public array $banners,
        public array $sections,
        public array $featuredSlugPaths,
        public array $pages,
        public array $photoPaths,
    ) {
        if (\count($banners) > Banner::MAX || \count($sections) > HomeSection::MAX || \count($featuredSlugPaths) > FeaturedCategories::MAX) {
            throw new \InvalidArgumentException('The demo content has more banners, sections or featured categories than the shop allows.');
        }
        if (\count(array_unique($featuredSlugPaths)) !== \count($featuredSlugPaths)) {
            throw new \InvalidArgumentException('The demo content features a category more than once.');
        }
        if ([] !== array_diff(InfoPageSlug::values(), array_keys($pages))) {
            throw new \InvalidArgumentException('The demo content must have every information page: '.implode(', ', InfoPageSlug::values()).'.');
        }

        try {
            foreach ($banners as $index => $banner) {
                if (!isset($photoPaths[$banner->imageFile])) {
                    throw new \InvalidArgumentException(\sprintf('The photo "%s" of the demo banner %d is not available.', $banner->imageFile, $index + 1));
                }
                BannerContent::of($index, self::SAMPLE_KEY, $banner->imageAlt, $banner->eyebrow, $banner->title, $banner->text, $banner->linkPath, $banner->linkLabel, true, null, null);
            }
            foreach ($sections as $index => $section) {
                $kind = HomeSectionKind::tryFrom($section->kind) ?? throw new \InvalidArgumentException(\sprintf('The demo section %d has an unknown kind "%s".', $index + 1, $section->kind));
                HomeSectionContent::of($kind, $section->title, null === $section->categorySlugPath ? null : self::SAMPLE_CATEGORY, $index, true);
            }
            foreach ($pages as $slug => $page) {
                if (null === InfoPageSlug::tryFrom((string) $slug)) {
                    throw new \InvalidArgumentException(\sprintf('"%s" is not an information page.', $slug));
                }
                InfoPageContent::of($page->title, $page->lead, $page->sections);
            }
        } catch (InvalidContent $e) {
            throw new \InvalidArgumentException(\sprintf('The demo content is invalid at %s: %s', $e->field, $e->getMessage()), 0, $e);
        }
    }
}
