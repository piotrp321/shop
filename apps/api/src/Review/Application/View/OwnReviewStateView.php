<?php

declare(strict_types=1);

namespace App\Review\Application\View;

/**
 * What the form of the store shows to a customer: whether they may review the product and their review, if any.
 */
final readonly class OwnReviewStateView
{
    public function __construct(public bool $eligible, public ?OwnReviewView $review)
    {
    }
}
