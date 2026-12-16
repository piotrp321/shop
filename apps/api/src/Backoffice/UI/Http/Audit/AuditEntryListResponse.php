<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryPage;
use App\Shared\UI\Http\BoundedCountResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the audit trail, newest first.')]
final readonly class AuditEntryListResponse
{
    /**
     * @param list<AuditEntryResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: AuditEntryResponse::class)))]
        public array $items,
        #[OA\Property(description: 'The `after` of the next page; null on the last one.', nullable: true)]
        public ?string $nextCursor,
        #[OA\Property(description: 'The count of the entries of the filters, only on the first page.', nullable: true, allOf: [new OA\Schema(ref: new Model(type: BoundedCountResponse::class))])]
        public ?BoundedCountResponse $total,
    ) {
    }

    public static function of(AuditEntryPage $page): self
    {
        return new self(array_map(AuditEntryResponse::of(...), $page->items), $page->nextCursor, BoundedCountResponse::ofNullable($page->total));
    }
}
