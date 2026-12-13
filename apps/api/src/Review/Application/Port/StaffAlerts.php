<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * Tells the staff who moderate that a review waits for moderation, in
 * the transaction of the change (its adapter writes the notification of Backoffice, so Review does not depend on it).
 */
interface StaffAlerts
{
    public function reviewPending(string $reviewId, \DateTimeImmutable $submittedAt): void;
}
