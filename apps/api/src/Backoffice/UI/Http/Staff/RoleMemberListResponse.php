<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleMemberPage;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the members of a role, by username.')]
final readonly class RoleMemberListResponse
{
    /**
     * @param list<RoleMemberResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: RoleMemberResponse::class)))]
        public array $items,
        #[OA\Property(description: 'The members matching the search on every page.', minimum: 0)]
        public int $total,
        #[OA\Property(minimum: 1)]
        public int $page,
        #[OA\Property(minimum: 1)]
        public int $perPage,
    ) {
    }

    public static function of(RoleMemberPage $page, int $number, int $perPage): self
    {
        return new self(array_map(RoleMemberResponse::of(...), $page->items), $page->total, $number, $perPage);
    }
}
