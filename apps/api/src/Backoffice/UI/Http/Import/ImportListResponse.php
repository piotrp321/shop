<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Import\ImportJob;
use App\Backoffice\Application\Import\ImportList;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A page of the CSV import jobs, the newest first.', required: ['items', 'nextCursor'])]
final readonly class ImportListResponse
{
    /**
     * @param list<ImportResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: ImportResponse::class)))]
        public array $items,
        #[OA\Property(description: 'Opaque cursor of the next page (send it as `after`), null on the last page.', nullable: true)]
        public ?string $nextCursor,
    ) {
    }

    /**
     * @param \Closure(ImportJob): bool $canManage
     */
    public static function of(ImportList $list, \Closure $canManage): self
    {
        return new self(array_map(static fn (ImportJob $job): ImportResponse => ImportResponse::of($job, $canManage($job)), $list->items), $list->next);
    }
}
