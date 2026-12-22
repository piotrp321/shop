<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportJob;
use App\Backoffice\Application\Export\ExportList;

final readonly class ExportListResponse
{
    /**
     * @param list<ExportResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {
    }

    /**
     * @param \Closure(ExportJob): bool $canManage
     */
    public static function of(ExportList $list, \Closure $canManage): self
    {
        return new self(array_map(static fn (ExportJob $job): ExportResponse => ExportResponse::of($job, $canManage($job)), $list->items), $list->next);
    }
}
