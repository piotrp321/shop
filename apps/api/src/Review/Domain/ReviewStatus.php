<?php

declare(strict_types=1);

namespace App\Review\Domain;

/**
 * A review waits for moderation (`pending`) after every write of the customer, is shown in the store once approved and
 * hidden once rejected (docs/features/reviews/spec.md, D4, D5).
 */
enum ReviewStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
