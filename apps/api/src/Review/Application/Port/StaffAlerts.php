<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * Tells the staff who moderate that a review entered the moderation queue, in the transaction of the change (its
 * adapter writes the notification of Backoffice, so Review does not depend on it). Each call is one entry: the adapter
 * stamps it with the current moment to the microsecond, since the clock of Review keeps whole seconds and a review may
 * be submitted, moderated and changed again within one.
 */
interface StaffAlerts
{
    public function reviewPending(string $reviewId): void;
}
