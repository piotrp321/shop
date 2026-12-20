<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessChange;

final readonly class AccessHistoryResponse
{
    /**
     * @param list<AccessChangeResponse> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {
    }

    /**
     * @param list<AccessChange> $changes one more than the page, to know whether a next one exists
     */
    public static function of(array $changes, int $limit): self
    {
        $page = \array_slice($changes, 0, $limit);

        return new self(
            array_map(AccessChangeResponse::of(...), $page),
            \count($changes) > $limit && [] !== $page ? $page[\count($page) - 1]->id : null,
        );
    }
}
