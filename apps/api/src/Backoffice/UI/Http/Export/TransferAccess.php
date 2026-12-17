<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportTypes;
use App\Backoffice\Application\Import\ImportTypes;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may see a transfer (docs/features/csv-transfer/spec.md, U3): the permission of its type at the moment of the
 * request, and its author or a staff member with `system.transfers.view_all` (docs/features/staff-rbac/spec.md), who
 * still sees only the types they may export or import. A job the staff member may not see is answered as if it did not
 * exist.
 *
 * Seeing is not changing: a job of another author is cancelled, approved, continued and deleted only with
 * `system.transfers.manage_all`.
 */
final readonly class TransferAccess
{
    public function __construct(private ExportTypes $types, private ImportTypes $importTypes, private Security $security)
    {
    }

    /**
     * @return list<string> every export type
     */
    public function knownTypes(): array
    {
        return $this->types->types();
    }

    public function mayExport(string $type): bool
    {
        $attribute = $this->types->attribute($type);

        return null !== $attribute && $this->security->isGranted($attribute);
    }

    /**
     * @return list<string> the export types the staff member has the permission of
     */
    public function exportTypes(): array
    {
        return array_values(array_filter($this->types->types(), $this->mayExport(...)));
    }

    /**
     * @return list<string> every import type
     */
    public function knownImportTypes(): array
    {
        return $this->importTypes->types();
    }

    public function mayImport(string $type): bool
    {
        $attribute = $this->importTypes->attribute($type);

        return null !== $attribute && $this->security->isGranted($attribute);
    }

    /**
     * @return list<string> the import types the staff member has the permission of
     */
    public function importTypes(): array
    {
        return array_values(array_filter($this->importTypes->types(), $this->mayImport(...)));
    }

    /**
     * The jobs of the other authors and the audit of the downloads (the types still limit what is seen).
     */
    public function seesAllAuthors(): bool
    {
        return $this->security->isGranted(PermissionCatalog::SYSTEM_TRANSFERS_VIEW_ALL);
    }

    public function sees(AuthenticatedStaffMember $staffMember, string $type, string $authorId): bool
    {
        return $this->mayExport($type) && $this->owns($staffMember, $authorId);
    }

    public function seesImport(AuthenticatedStaffMember $staffMember, string $type, string $authorId): bool
    {
        return $this->mayImport($type) && $this->owns($staffMember, $authorId);
    }

    /**
     * Whether the staff member may change a job they see: their own, or anyone's with `system.transfers.manage_all`.
     */
    public function manages(AuthenticatedStaffMember $staffMember, string $authorId): bool
    {
        return $authorId === $staffMember->id() || $this->security->isGranted(PermissionCatalog::SYSTEM_TRANSFERS_MANAGE_ALL);
    }

    private function owns(AuthenticatedStaffMember $staffMember, string $authorId): bool
    {
        return $authorId === $staffMember->id() || $this->seesAllAuthors();
    }
}
