<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\InfoPageView;

final readonly class InfoPageResponse
{
    /**
     * @param list<InfoPageSectionResponse> $sections
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $lead,
        public array $sections,
        public string $updatedAt,
        public int $version,
    ) {
    }

    public static function of(InfoPageView $page): self
    {
        return new self(
            $page->slug,
            $page->title,
            $page->lead,
            array_map(static fn (array $section): InfoPageSectionResponse => new InfoPageSectionResponse($section['heading'], $section['body']), $page->sections),
            Moment::format($page->updatedAt) ?? '',
            $page->version,
        );
    }
}
