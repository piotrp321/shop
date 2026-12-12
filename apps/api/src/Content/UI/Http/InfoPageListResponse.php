<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Content\Application\Query\InfoPageView;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The information pages of the store, each with its content.', required: ['items'])]
final readonly class InfoPageListResponse
{
    /**
     * @param list<InfoPageResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: InfoPageResponse::class)))]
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
