<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\InfoPageView;

final readonly class InfoPageListResponse
{
    /**
     * @param list<InfoPageResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }

    /**
     * @param list<InfoPageView> $pages
     */
    public static function of(array $pages): self
    {
        return new self(array_map(InfoPageResponse::of(...), $pages));
    }
}
