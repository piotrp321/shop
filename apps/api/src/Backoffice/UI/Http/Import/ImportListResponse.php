<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

use App\Backoffice\Application\Import\ImportJob;
use App\Backoffice\Application\Import\ImportList;

final readonly class ImportListResponse
{
    /**
     * @param list<ImportResponse> $items
     */
    public function __construct(
        public array $items,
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
