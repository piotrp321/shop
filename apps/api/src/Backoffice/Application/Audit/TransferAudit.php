<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

use App\Backoffice\Application\Export\ExportTypes;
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
