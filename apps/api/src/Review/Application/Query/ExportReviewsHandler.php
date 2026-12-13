<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\Port\ProductLabels;
use App\Review\Application\Port\ReviewReader;
use App\Review\Application\View\BackofficeReviewView;
use App\Shared\Domain\CursorText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The reviews by id, newest first: the id (UUIDv7) is set at the first write of the customer and never changes, while
 * the moment of the last write (the order of the list) moves with every edit, so the id keeps a review in its place
 * while the export runs and exports it at most once (E4). Only the reviews first written at or before the start of the
 * job; one more than the limit is read to tell the end. Nothing is counted.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportReviewsHandler
{
    public function __construct(private ReviewReader $reader, private ProductLabels $labels)
    {
    }

    /**
     * @throws InvalidReviewCursor a cursor that is not of this export
     */
    public function __invoke(ExportReviews $query): ReviewExportPage
    {
        $after = $query->cursor['after'] ?? null;
        if (null !== $query->cursor && [] !== $query->cursor && !CursorText::isUuid($after)) {
            throw new InvalidReviewCursor();
        }

        $rows = $this->reader->exportPage($query->status, \is_string($after) ? $after : null, $query->startedAt, $query->limit + 1, $query->productId);
        $ended = \count($rows) <= $query->limit;
        $rows = \array_slice($rows, 0, $query->limit);
        $labels = [] === $rows ? [] : $this->labels->of(array_values(array_unique(array_map(static fn ($row): string => $row->productId, $rows))), thumbnails: false);
        $last = array_last($rows);

        return new ReviewExportPage(
            array_map(static fn ($row): BackofficeReviewView => new BackofficeReviewView($row, $labels[$row->productId] ?? null), $rows),
            null === $last ? ($query->cursor ?? []) : ['after' => $last->id],
            $ended,
        );
    }
}
