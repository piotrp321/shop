<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportList;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the CSV export jobs, the newest first.', required: ['items', 'nextCursor'])]
final readonly class ExportListResponse
{
    /**
     * @param list<ExportResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: ExportResponse::class)))]
        public array $items,
        #[OA\Property(description: 'Opaque cursor of the next page (send it as `after`), null on the last page.', nullable: true)]
        public ?string $nextCursor,
    ) {
    }

    public static function of(ExportList $list): self
    {
        return new self(array_map(ExportResponse::of(...), $list->items), $list->next);
    }
}
