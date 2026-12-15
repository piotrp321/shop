<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\ListedPromotion;
use App\Pricing\Application\Port\PromotionFilter;
use App\Pricing\Application\Port\PromotionReader;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use App\Pricing\Domain\Promotion\PromotionStatus;
use App\Shared\Domain\BoundedCount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListPromotionsHandler
{
    public function __construct(
        private PromotionReader $promotions,
        private Clock $clock,
        private CatalogCategories $categories,
    ) {
    }

    /**
     * The filters and the status of each item are taken at one moment. One promotion more than the page is
     * read: its presence is what tells there is a next page. The first page (no cursor) also carries the bounded
     * total of the filters: the number of its rows when there is no next page (nothing to count), otherwise
     * the reader counts, never the table whole.
     *
     * @throws InvalidPromotionCursor
     */
    public function __invoke(ListPromotions $query): PromotionList
    {
        $after = null === $query->after ? null : PromotionCursor::decode($query->after);
        $now = $this->clock->now();

        $filter = new PromotionFilter($query->status, $query->type, $query->name);
        $promotions = $this->promotions->page($filter, $now, $after, $query->perPage + 1);
        $next = null;
        if (\count($promotions) > $query->perPage) {
            $promotions = \array_slice($promotions, 0, $query->perPage);
            $next = PromotionCursor::after($promotions[$query->perPage - 1])->encode();
            $total = null === $after ? $this->promotions->count($filter, $now) : null;
        } else {
            $total = null === $after ? new BoundedCount(\count($promotions), false) : null;
        }

        return new PromotionList(self::items($promotions, $now, $this->categories), $next, $total);
    }

    /**
     * The promotions as items of a list, with one read of the names of their categories.
     *
     * @param list<ListedPromotion> $promotions
     *
     * @return list<PromotionListItem>
     */
    public static function items(array $promotions, \DateTimeImmutable $now, CatalogCategories $categories): array
    {
        $names = $categories->namesOf(array_values(array_filter(array_map(
            static fn (ListedPromotion $promotion): ?CategoryId => null === $promotion->terms->categoryId ? null : CategoryId::fromString($promotion->terms->categoryId),
            $promotions,
        ))));

        return array_map(static fn (ListedPromotion $promotion): PromotionListItem => self::item($promotion, $now, $names), $promotions);
    }

    /**
     * The promotion as an item of the list, with its status at the moment and the name of its category.
     *
     * @param array<string, string> $categoryNames by category id
     */
    private static function item(ListedPromotion $promotion, \DateTimeImmutable $now, array $categoryNames): PromotionListItem
    {
        return new PromotionListItem(
            $promotion->id,
            $promotion->name,
            $promotion->terms->withCategoryName(null === $promotion->terms->categoryId ? null : $categoryNames[$promotion->terms->categoryId] ?? null),
            $promotion->startsAt,
            $promotion->endsAt,
            PromotionStatus::of(PromotionPeriod::of($promotion->startsAt, $promotion->endsAt), $now),
            $promotion->variantCount,
            $promotion->version,
        );
    }
}
