<?php

declare(strict_types=1);

namespace App\Review\Application\Audit;

use App\Review\Domain\ProductReview;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resource of a review (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"): its status.
 * The text of the review and the name of its author are a customer's personal data and are not on the list.
 */
final class ReviewAudit
{
    public static function review(): AuditResource
    {
        return new AuditResource('review', ['status']);
    }

    public static function label(ProductReview $review): string
    {
        return \sprintf('Opinia %d/5', $review->rating());
    }
}
