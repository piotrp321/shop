<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;

final readonly class HomeSectionListResponse
{
    /**
     * @param list<HomeSectionResponse> $items
     */
    public function __construct(
        public array $items,
    ) {
    }

    /**
     * @param list<HomeSectionView> $sections
     */
    public static function of(array $sections): self
    {
        return new self(array_map(HomeSectionResponse::of(...), $sections));
    }
}
