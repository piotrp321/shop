<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\Port\ProductLabels;
use App\Review\Application\Port\ReviewReader;
use App\Review\Application\View\BackofficeReviewListView;
use App\Review\Application\View\BackofficeReviewView;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The total only on the first page with a next one (BoundedCounter); the names and thumbnails of the products of the page in one read.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListBackofficeReviewsHandler
{
    public function __construct(private ReviewReader $reader, private ProductLabels $labels)
    {
    }

    /**
     * @throws InvalidReviewCursor
     */
    public function __invoke(ListBackofficeReviews $query): BackofficeReviewListView
    {
        $after = null === $query->cursor ? null : BackofficeReviewCursor::decode($query->cursor);
        $rows = $this->reader->page($query->status, $after, $query->perPage + 1, $query->productId);
        $hasNext = \count($rows) > $query->perPage;
        $rows = \array_slice($rows, 0, $query->perPage);
        $labels = [] === $rows ? [] : $this->labels->of(array_values(array_unique(array_map(static fn ($row): string => $row->productId, $rows))));
        $last = $rows[\count($rows) - 1] ?? null;

        return new BackofficeReviewListView(
            array_map(static fn ($row): BackofficeReviewView => new BackofficeReviewView($row, $labels[$row->productId] ?? null), $rows),
            $hasNext && null !== $last ? BackofficeReviewCursor::after($last)->encode() : null,
            null === $after && $hasNext ? $this->reader->count($query->status, productId: $query->productId) : null,
        );
    }
}
