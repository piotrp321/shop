<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Staff\StaffAccountViewPage;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the staff accounts, filtered and sorted.')]
final readonly class StaffListResponse
{
    /**
     * @param list<StaffAccountResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: StaffAccountResponse::class)))]
        public array $items,
        #[OA\Property(description: 'The accounts of every page.', minimum: 0)]
        public int $total,
        #[OA\Property(minimum: 1)]
        public int $page,
        #[OA\Property(minimum: 1)]
        public int $perPage,
    ) {
    }

    public static function of(StaffAccountViewPage $page, int $number, int $perPage): self
    {
        return new self(array_map(StaffAccountResponse::of(...), $page->items), $page->total, $number, $perPage);
    }
}
