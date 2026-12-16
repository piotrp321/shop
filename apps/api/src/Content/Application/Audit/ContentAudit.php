<?php

declare(strict_types=1);

namespace App\Content\Application\Audit;

use App\Content\Domain\BannerContent;
use App\Content\Domain\HomeSectionContent;
use App\Content\Domain\InfoPageContent;
use App\Content\Domain\PageSection;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of the editable content (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"): a banner,
 * a section of the home page, the featured categories and an info page. The bodies of the sections of a page are
 * written as hashes, so an entry shows which section changed, not its text.
 */
final class ContentAudit
{
    /** The id of the one list of the featured categories. */
    public const string FEATURED_ID = 'home';

    public static function banner(): AuditResource
    {
        return new AuditResource('banner', [
            'position', 'imageKey', 'imageAlt', 'eyebrow', 'title', 'text', 'linkPath', 'linkLabel', 'active',
            'visibleFrom', 'visibleUntil',
        ]);
    }

    public static function homeSection(): AuditResource
    {
        return new AuditResource('home_section', ['kind', 'title', 'categoryId', 'position', 'active']);
    }

    public static function featuredCategories(): AuditResource
    {
        return new AuditResource('featured_categories', ['categoryIds']);
    }

    public static function infoPage(): AuditResource
    {
        return new AuditResource('info_page', ['title', 'lead', 'sections']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function bannerState(BannerContent $content): array
    {
        return [
            'position' => $content->position,
            'imageKey' => $content->imageKey,
            'imageAlt' => $content->imageAlt,
            'eyebrow' => $content->eyebrow,
            'title' => $content->title,
            'text' => $content->text,
            'linkPath' => $content->linkPath,
            'linkLabel' => $content->linkLabel,
            'active' => $content->active,
            'visibleFrom' => $content->visibleFrom?->format(\DATE_ATOM),
            'visibleUntil' => $content->visibleUntil?->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function homeSectionState(HomeSectionContent $content): array
    {
        return [
            'kind' => $content->kind->value,
            'title' => $content->title,
            'categoryId' => $content->categoryId,
            'position' => $content->position,
            'active' => $content->active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function infoPageState(InfoPageContent $content): array
    {
        return [
            'title' => $content->title,
            'lead' => $content->lead,
            'sections' => array_map(
                static fn (PageSection $section): array => ['heading' => $section->heading, 'bodyHash' => hash('sha256', $section->body)],
                $content->sections,
            ),
        ];
    }
}
