<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

use App\Content\Application\Port\BannerImages;
use App\Content\Application\Port\Categories;
use App\Content\Application\Port\Clock;
use App\Content\Domain\Banner;
use App\Content\Domain\BannerContent;
use App\Content\Domain\BannerRepository;
use App\Content\Domain\ContentLimitReached;
use App\Content\Domain\ContentModifiedConcurrently;
use App\Content\Domain\ContentNotFound;
use App\Content\Domain\FeaturedCategoriesRepository;
use App\Content\Domain\HomeSection;
use App\Content\Domain\HomeSectionContent;
use App\Content\Domain\HomeSectionKind;
use App\Content\Domain\HomeSectionRepository;
use App\Content\Domain\InfoPage;
use App\Content\Domain\InfoPageContent;
use App\Content\Domain\InfoPageRepository;
use App\Content\Domain\InfoPageSlug;
use App\Content\Domain\InvalidContent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every write of the editable content, each in the transaction of command.bus, without a lock: the object (404), the
 * values (422), the version the change is based on (409), then the save, whose versioned UPDATE checks the version once
 * more. What lives in another place is checked through a port before the save: the photo of a banner is stored (422 at
 * `imageKey`), the category of a section exists (422 at `categoryId`).
 */
final readonly class ContentCommands
{
    public function __construct(
        private BannerRepository $banners,
        private HomeSectionRepository $sections,
        private FeaturedCategoriesRepository $featured,
        private InfoPageRepository $pages,
        private BannerImages $images,
        private Categories $categories,
        private Clock $clock,
    ) {
    }

    /**
     * @throws InvalidContent
     * @throws ContentLimitReached
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function createBanner(CreateBanner $command): void
    {
        $content = $this->bannerContent($command->banner);
        $this->banners->save(Banner::create($command->id, $content, $this->banners->count(), $this->clock->now()));
    }

    /**
     * @throws ContentNotFound
     * @throws InvalidContent
     * @throws ContentModifiedConcurrently
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function reviseBanner(ReviseBanner $command): void
    {
        $banner = $this->banners->find($command->id) ?? throw ContentNotFound::banner();
        // The version first: a stale write is a conflict whatever the state of the storage. The photo is looked up only
        // when the banner changes it, so hiding a banner works while the storage is unavailable.
        if ($banner->version() !== $command->expectedVersion) {
            throw new ContentModifiedConcurrently();
        }
        $content = $this->bannerContent($command->banner, $banner->content()->imageKey);
        $banner->revise($content, $this->clock->now());
        $this->banners->save($banner);
    }

    /**
     * @throws ContentNotFound
     * @throws ContentModifiedConcurrently
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function deleteBanner(DeleteBanner $command): void
    {
        $banner = $this->banners->find($command->id) ?? throw ContentNotFound::banner();
        if ($banner->version() !== $command->expectedVersion) {
            throw new ContentModifiedConcurrently();
        }
        $this->banners->delete($banner);
    }

    /**
     * @throws ContentNotFound
     * @throws ContentModifiedConcurrently
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function deleteHomeSection(DeleteHomeSection $command): void
    {
        $section = $this->sections->find($command->id) ?? throw ContentNotFound::section();
        if ($section->version() !== $command->expectedVersion) {
            throw new ContentModifiedConcurrently();
        }
        $this->sections->delete($section);
    }

    /**
     * @throws InvalidContent
     * @throws ContentLimitReached
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function createHomeSection(CreateHomeSection $command): void
    {
        $content = $this->sectionContent($command->section);
        $this->sections->save(HomeSection::create($command->id, $content, $this->sections->count(), $this->clock->now()));
    }

    /**
     * @throws ContentNotFound
     * @throws InvalidContent
     * @throws ContentModifiedConcurrently
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function reviseHomeSection(ReviseHomeSection $command): void
    {
        $section = $this->sections->find($command->id) ?? throw ContentNotFound::section();
        $content = $this->sectionContent($command->section);
        if ($section->version() !== $command->expectedVersion) {
            throw new ContentModifiedConcurrently();
        }
        $section->revise($content, $this->clock->now());
        $this->sections->save($section);
    }

    /**
     * @throws InvalidContent
     * @throws ContentModifiedConcurrently
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function replaceFeaturedCategories(ReplaceFeaturedCategories $command): void
    {
        $list = $this->featured->get();
        $storedVersion = $list->version();
        $list->replace($command->categoryIds);
        // The ids in the one form the list keeps (lower case), in the order of the request.
        $ids = $list->categoryIds();
        $missing = $this->categories->missing($ids);
        if ([] !== $missing) {
            $index = array_search($missing[0], $ids, true);
            throw new InvalidContent(\sprintf('categoryIds[%d]', $index), 'Kategoria nie istnieje.');
        }
        if ($storedVersion !== $command->expectedVersion) {
            throw new ContentModifiedConcurrently();
        }
        $this->featured->save($list);
    }

    /**
     * @throws ContentNotFound
     * @throws InvalidContent
     * @throws ContentModifiedConcurrently
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function reviseInfoPage(ReviseInfoPage $command): void
    {
        $page = $this->pages->find(InfoPageSlug::tryFrom($command->slug) ?? throw ContentNotFound::page()) ?? throw ContentNotFound::page();
        $content = $this->pageContent($command->page);
        if ($page->version() !== $command->expectedVersion) {
            throw new ContentModifiedConcurrently();
        }
        $page->revise($content, $this->clock->now());
        $this->pages->save($page);
    }

    /**
     * @throws InvalidContent
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function createInfoPage(CreateInfoPage $command): void
    {
        $slug = InfoPageSlug::tryFrom($command->slug) ?? throw new InvalidContent('slug', 'Nieznana strona.');
        $this->pages->save(InfoPage::create($slug, $this->pageContent($command->page), $this->clock->now()));
    }

    /**
     * @param string|null $storedKey the photo the banner already has: not looked up again when the data keeps it
     */
    private function bannerContent(BannerData $data, ?string $storedKey = null): BannerContent
    {
        $content = BannerContent::of(
            $data->position,
            $data->imageKey,
            $data->imageAlt,
            $data->eyebrow,
            $data->title,
            $data->text,
            $data->linkPath,
            $data->linkLabel,
            $data->active,
            $data->visibleFrom,
            $data->visibleUntil,
        );
        if ($content->imageKey !== $storedKey && !$this->images->exists($content->imageKey)) {
            throw new InvalidContent('imageKey', 'Nie znaleziono zdjęcia o tym kluczu. Wgraj zdjęcie ponownie.');
        }

        return $content;
    }

    private function sectionContent(HomeSectionData $data): HomeSectionContent
    {
        $kind = HomeSectionKind::tryFrom($data->kind) ?? throw new InvalidContent('kind', 'Rodzaj sekcji jest nieprawidłowy.');
        $content = HomeSectionContent::of($kind, $data->title, $data->categoryId, $data->position, $data->active);
        if (null !== $content->categoryId && [] !== $this->categories->missing([$content->categoryId])) {
            throw new InvalidContent('categoryId', 'Kategoria nie istnieje.');
        }

        return $content;
    }

    private function pageContent(InfoPageData $data): InfoPageContent
    {
        return InfoPageContent::of($data->title, $data->lead, $data->sections);
    }
}
