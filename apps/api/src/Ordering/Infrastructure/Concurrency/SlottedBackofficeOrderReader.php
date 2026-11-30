<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Concurrency;

use App\Ordering\Application\Port\BackofficeOrderFilter;
use App\Ordering\Application\Port\BackofficeOrderReader;
use App\Ordering\Application\Query\BackofficeOrderCursor;
use App\Shared\Domain\BoundedCount;

/**
 * The order list of the panel with a search phrase (a number, an email or a fragment) reads its page and its counter in
 * a panel place of the pod (docs/features/overload-protection/spec.md, R4); the list without a phrase has no limit.
 */
final readonly class SlottedBackofficeOrderReader implements BackofficeOrderReader
{
    public function __construct(private BackofficeOrderReader $inner, private PanelQuerySlots $places)
    {
    }

    public function page(BackofficeOrderFilter $filter, ?BackofficeOrderCursor $after, int $limit): array
    {
        $read = fn (): array => $this->inner->page($filter, $after, $limit);

        return self::searches($filter) ? $this->places->run('orders', $read) : $read();
    }

    public function count(BackofficeOrderFilter $filter, int $limit = 10_000): BoundedCount
    {
        $count = fn (): BoundedCount => $this->inner->count($filter, $limit);

        return self::searches($filter) ? $this->places->run('orders', $count) : $count();
    }

    private static function searches(BackofficeOrderFilter $filter): bool
    {
        return null !== $filter->number || null !== $filter->email || null !== $filter->fragment;
    }
}
