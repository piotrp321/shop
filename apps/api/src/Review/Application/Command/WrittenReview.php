<?php

declare(strict_types=1);

namespace App\Review\Application\Command;

use App\Review\Application\View\OwnReviewView;

final readonly class WrittenReview
{
    public function __construct(public OwnReviewView $review, public bool $created)
    {
    }
}
