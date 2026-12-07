<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\ListedPromotion;
use App\Pricing\Application\Port\PromotionReader;
use App\Shared\Domain\CursorText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportPromotionsHandler
{
    public function __construct(private PromotionReader $promotions)
    {
    }

    /**
     * The promotions by id, a key that never changes, so a promotion revised while the export runs is exported once (E4);
     * the start of the list's order is revisable. The status filter and the status of each item are taken at the start of
     * the job. Only the promotions created at or before it; one promotion more than the limit is read to tell the end.
     *
     * @throws InvalidPromotionCursor a cursor that is not of this export
     */
    public function __invoke(ExportPromotions $query): PromotionExportPage
    {
        $after = self::after($query->cursor);
        $promotions = $this->promotions->exportPage($query->status, $query->startedAt, $after, $query->limit + 1);
        $ended = \count($promotions) <= $query->limit;
        $promotions = \array_slice($promotions, 0, $query->limit);
        $last = array_last($promotions);

        return new PromotionExportPage(
            array_map(static fn (ListedPromotion $promotion): PromotionListItem => ListPromotionsHandler::item($promotion, $query->startedAt), $promotions),
            null === $last ? ($query->cursor ?? []) : ['after' => $last->id],
            $ended,
        );
    }

    /**
     * @param array<string, mixed>|null $cursor
     *
     * @throws InvalidPromotionCursor
     */
    private static function after(?array $cursor): ?string
    {
        if (null === $cursor || [] === $cursor) {
            return null;
        }
        $id = $cursor['after'] ?? null;

        return CursorText::isUuid($id) ? $id : throw new InvalidPromotionCursor();
    }
}
