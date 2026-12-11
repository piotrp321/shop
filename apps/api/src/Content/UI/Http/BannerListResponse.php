<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\BannerView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'Every banner (at most 10), without pages, by position.', required: ['items'])]
final readonly class BannerListResponse
{
    /**
     * @param list<BannerResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: BannerResponse::class)))]
        public array $items,
    ) {
    }

    /**
     * @param list<BannerView> $banners
     */
    public static function of(array $banners): self
    {
        return new self(array_map(BannerResponse::of(...), $banners));
    }
}
