<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\Port\PurchasedProducts;
use App\Review\Application\Port\ReviewReader;
use App\Review\Application\View\OwnReviewStateView;
use App\Review\Application\View\OwnReviewView;
use App\Review\Domain\ReviewNotFound;
use App\Review\Domain\ReviewUuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOwnReviewHandler
{
    public function __construct(private ReviewReader $reader, private PurchasedProducts $purchases)
    {
    }

    /**
     * @throws ReviewNotFound the product id is no UUID
     */
    public function __invoke(GetOwnReview $query): OwnReviewStateView
    {
        if (!ReviewUuid::isValid($query->productId)) {
            throw ReviewNotFound::product();
        }
        $productId = strtolower($query->productId);
        $review = $this->reader->own($productId, $query->customerId);

        return new OwnReviewStateView(
            null !== $review || $this->purchases->received($query->customerId, $productId),
            null === $review ? null : OwnReviewView::listed($review),
        );
    }
}
