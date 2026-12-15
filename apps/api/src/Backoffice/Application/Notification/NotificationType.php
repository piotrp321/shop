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
    /** An own CSV export is ready; the label of an own type is the name of the file. */
    case ExportFinished = 'export_finished';
    /** An own CSV export failed. */
    case ExportFailed = 'export_failed';
    /** An own CSV export was cancelled (by its author or an administrator). */
    case ExportCancelled = 'export_cancelled';
    /** An own CSV import was validated and waits for the approval. */
    case ImportAwaitingApproval = 'import_awaiting_approval';
    /** An own CSV import completed without an error. */
    case ImportFinished = 'import_finished';
    /** An own CSV import completed, some rows with errors. */
    case ImportFinishedWithErrors = 'import_finished_with_errors';
    /** An own CSV import failed. */
    case ImportFailed = 'import_failed';
    /** An own CSV import was cancelled (by its author, an administrator, or as given up on). */
    case ImportCancelled = 'import_cancelled';

    public function isOwn(): bool
    {
        return !\in_array($this, [self::ReviewPending, self::ReturnRequestSubmitted, self::RefundRequired], true);
    }

    /**
     * The notification of the end of an own export in the given status.
     */
    public static function exportEnded(string $status): self
    {
        return match ($status) {
            'completed' => self::ExportFinished,
            'cancelled' => self::ExportCancelled,
            default => self::ExportFailed,
        };
    }

    /**
     * The notification of the end of an own import in the given status.
     */
    public static function importEnded(string $status): self
    {
        return match ($status) {
            'completed' => self::ImportFinished,
            'completed_with_errors' => self::ImportFinishedWithErrors,
            'cancelled' => self::ImportCancelled,
            default => self::ImportFailed,
        };
    }
}
