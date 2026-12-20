<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\InfoPageView;

final readonly class PublicPageResponse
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
    ) {
    }

    public static function of(InfoPageView $page): self
    {
        $response = InfoPageResponse::of($page);

        return new self($response->slug, $response->title, $response->lead, $response->sections, $response->updatedAt);
    }
}
