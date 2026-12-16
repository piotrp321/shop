<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\HomeSectionView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Every section of the home page (at most 8), without pages, by position.', required: ['items'])]
final readonly class HomeSectionListResponse
{
    /**
     * @param list<HomeSectionResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: HomeSectionResponse::class)))]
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
