<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

/**
 * The closed list of panel notifications (docs/features/staff-profile/spec.md). A type for a group of staff is shown
 * to whoever has the permission to act on its subject (NotificationAudience); an own type only to its recipient.
 */
enum NotificationType: string
{
    /** A review entered the moderation queue (written, or rewritten after a moderation). */
    case ReviewPending = 'review_pending';
    /** A customer submitted a return or complaint request. */
    case ReturnRequestSubmitted = 'return_request_submitted';
    /** A succeeded payment requires a manual refund. */
    case RefundRequired = 'refund_required';
    /** An own CSV export ended (ready or failed). */
    case ExportFinished = 'export_finished';
    /** An own CSV import was validated and waits for the approval. */
    case ImportAwaitingApproval = 'import_awaiting_approval';
    /** An own CSV import ended (completed, with errors or failed). */
    case ImportFinished = 'import_finished';

    public function isOwn(): bool
    {
        return \in_array($this, [self::ExportFinished, self::ImportAwaitingApproval, self::ImportFinished], true);
    }
}
