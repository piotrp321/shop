<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

use App\Backoffice\Application\Export\ExportTypes;
use App\Backoffice\Application\Import\ImportJob;
use App\Backoffice\Application\Import\ImportTypes;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of the CSV transfers (docs/features/audit-log/spec.md, "Zakres audytu (D1)"): an export job (its
 * type, the names of its filters without their values, which may hold a customer's name or e-mail, and the name of the
 * file) and an import job (its type, file, size, status). Downloading a file is an action of the job with the kind of
 * the file; the result of an import is its summary.
 */
final class TransferAudit
{
    public const string DOWNLOADED = 'downloaded';
    public const string CANCELLED = 'cancelled';
    public const string UPLOADED = 'uploaded';
    public const string APPROVED = 'approved';
    public const string COMPLETED = 'completed';

    /**
     * The counts of what the execution of an import wrote, the summary of its entry of completion.
     *
     * @return array{created: int, changed: int, unchanged: int, applied: int, failed: int}
     */
    public static function importCounts(int $created, int $changed, int $unchanged, int $applied, int $failed): array
    {
        return ['created' => $created, 'changed' => $changed, 'unchanged' => $unchanged, 'applied' => $applied, 'failed' => $failed];
    }

    /**
     * The entry of a cancelled or deleted import with the counts of what its execution wrote, when it was approved: the
     * units applied before stay, and a job stopped before its end has no entry of completion. Before the approval the
     * counts are those the validation expected, so the entry has none.
     */
    public static function executed(ImportJob $job, AuditChange $change): AuditChange
    {
        return null === $job->approvedAt
            ? $change
            : $change->withSummary(self::importCounts($job->created, $job->changed, $job->unchanged, $job->appliedRows, $job->failedRows));
    }

    public static function export(): AuditResource
    {
        return new AuditResource('export', ['type', 'filters', 'fileName', 'file']);
    }

    public static function import(): AuditResource
    {
        return new AuditResource('import', ['type', 'fileName', 'size', 'status', 'file']);
    }

    /**
     * @param array<string, string> $filters
     *
     * @return array{type: string, filters: list<string>, fileName: string}
     */
    public static function exportFields(string $type, array $filters, string $fileName): array
    {
        $names = array_keys($filters);
        sort($names);

        return ['type' => $type, 'filters' => $names, 'fileName' => $fileName];
    }

    /**
     * The entry of an export job with the permission of its type: the routes of the transfers check it per job.
     */
    public static function ofExport(ExportTypes $types, string $type, AuditChange $change): AuditChange
    {
        $permission = $types->attribute($type);

        return null === $permission ? $change : $change->withPermission($permission);
    }

    /**
     * The entry of an import job with the permission of its type.
     */
    public static function ofImport(ImportTypes $types, string $type, AuditChange $change): AuditChange
    {
        $permission = $types->attribute($type);

        return null === $permission ? $change : $change->withPermission($permission);
    }
}
