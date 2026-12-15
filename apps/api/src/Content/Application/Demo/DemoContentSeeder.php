<?php

declare(strict_types=1);

namespace App\Content\Application\Demo;

use App\Content\Application\Command\BannerData;
use App\Content\Application\Command\CreateBanner;
use App\Content\Application\Command\CreateHomeSection;
use App\Content\Application\Command\CreateInfoPage;
use App\Content\Application\Command\HomeSectionData;
use App\Content\Application\Command\ReplaceFeaturedCategories;
use App\Content\Application\ContentImagesUnavailable;
use App\Content\Application\Port\BannerImages;
use App\Content\Application\Port\Categories;
use App\Content\Application\Port\Clock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Creates the demo content through the application commands (the `command.bus`, injected by the parameter name): the
 * photos are stored once each, then the banners, the sections, the featured categories and the pages, every one in its
 * own transaction. The content and the photos are already checked and stored; the tables must be empty (see ContentReset).
 */
final readonly class DemoContentSeeder
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private BannerImages $images,
        private Categories $categories,
        private Clock $clock,
    ) {
    }

    /**
     * The categories the content names are read first, so a slug path no category has stops the seed before it writes.
     *
     * @throws \InvalidArgumentException when a category of a slug path does not exist
     */
    public function categoryIds(DemoContent $content): DemoCategoryIds
    {
        $paths = $content->featuredSlugPaths;
        foreach ($content->sections as $section) {
            if (null !== $section->categorySlugPath) {
                $paths[] = $section->categorySlugPath;
            }
        }
        $ids = $this->categories->idsBySlugPath($paths);
        foreach (array_unique($paths) as $path) {
            if (!isset($ids[$path])) {
                throw new \InvalidArgumentException(\sprintf('The demo content names the category "%s", which does not exist (seed the catalog first).', $path));
            }
        }

        return new DemoCategoryIds($ids);
    }

    /**
     * Reads and stores every photo (the content is untouched yet, so a missing file or an unavailable storage stops the
     * seed before the reset).
     *
     * @return array<string, string> the storage key of each photo file
     *
     * @throws \InvalidArgumentException when a photo cannot be read
     * @throws ContentImagesUnavailable  when the storage cannot be reached
     */
    public function storePhotos(DemoContent $content): array
    {
        $keys = [];
        foreach ($content->photoPaths as $file => $path) {
            $contents = @file_get_contents($path);
            if (false === $contents) {
                throw new \InvalidArgumentException(\sprintf('The demo photo "%s" could not be read.', $path));
            }
            $keys[$file] = $this->images->store($contents);
        }

        return $keys;
    }

    /**
     * @param array<string, string> $keys the result of storePhotos()
     *
     * @return array{banners: int, sections: int, featuredCategories: int, pages: int}
     */
    public function seed(DemoContent $content, DemoCategoryIds $categoryIds, array $keys): array
    {
        $now = $this->clock->now();
        foreach ($content->banners as $index => $banner) {
            $from = null === $banner->startsInDays ? null : $now->modify(\sprintf('%+d days', $banner->startsInDays));
            $until = null === $from || null === $banner->days ? null : $from->modify(\sprintf('+%d days', $banner->days));
            $this->commandBus->dispatch(new CreateBanner(Uuid::v7()->toRfc4122(), new BannerData(
                $index, $keys[$banner->imageFile], $banner->imageAlt, $banner->eyebrow, $banner->title, $banner->text, $banner->linkPath, $banner->linkLabel, $banner->active, $from, $until,
            )));
        }
        foreach ($content->sections as $index => $section) {
            $this->commandBus->dispatch(new CreateHomeSection(Uuid::v7()->toRfc4122(), new HomeSectionData(
                $section->kind, $section->title, null === $section->categorySlugPath ? null : $categoryIds->of($section->categorySlugPath), $index, $section->active,
            )));
        }
        if ([] !== $content->featuredSlugPaths) {
            $this->commandBus->dispatch(new ReplaceFeaturedCategories(array_map($categoryIds->of(...), $content->featuredSlugPaths), 0));
        }
        foreach ($content->pages as $slug => $page) {
            $this->commandBus->dispatch(new CreateInfoPage((string) $slug, $page));
        }

        return [
            'banners' => \count($content->banners),
            'sections' => \count($content->sections),
            'featuredCategories' => \count($content->featuredSlugPaths),
            'pages' => \count($content->pages),
        ];
    }
}
