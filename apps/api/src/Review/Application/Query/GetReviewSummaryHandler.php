<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\View\RatingSummaryView;
use App\Review\Domain\ProductRatings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetReviewSummaryHandler
{
    public function __construct(private ProductRatings $ratings)
    {
    }

    public function __invoke(GetReviewSummary $query): RatingSummaryView
    {
        return RatingSummaryView::of($this->ratings->total());
    }
}
