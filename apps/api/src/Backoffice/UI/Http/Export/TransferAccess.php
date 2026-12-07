<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Export;

use App\Backoffice\Application\Export\ExportTypes;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may see a transfer (docs/features/csv-transfer/spec.md, U3): the permission of its type at the moment of the
 * request, and its author or an administrator. A job the staff member may not see is answered as if it did not exist.
 */
final readonly class TransferAccess
{
    private const string ADMIN = 'admin';

    public function __construct(private ExportTypes $types, private Security $security)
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

    public function isAdmin(AuthenticatedStaffMember $staffMember): bool
    {
        return \in_array(self::ADMIN, $staffMember->staffRoles(), true);
    }

    public function sees(AuthenticatedStaffMember $staffMember, string $type, string $authorId): bool
    {
        return $this->mayExport($type) && ($authorId === $staffMember->id() || $this->isAdmin($staffMember));
    }
}
