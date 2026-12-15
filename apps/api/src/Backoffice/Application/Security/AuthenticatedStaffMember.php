<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Security;

/**
 * The staff member who sent the request, as identified by a valid access token of the `backoffice` realm, with the
 * permissions read once for the request (docs/features/staff-rbac/spec.md, "Wymuszanie w API").
 */
interface AuthenticatedStaffMember
{
    /**
     * The `sub` of the token: the stable staff member id, recorded with the changes they make.
     */
    public function id(): string;

    public function username(): string;

    /** The full name of the account (the `name` claim), null when the account has none. */
    public function name(): ?string;

    /** The e-mail of the account (the `email` claim), null when the account has none. */
    public function email(): ?string;

    /** The realm role `admin`: every permission, managed outside the panel. */
    public function isSuperAdmin(): bool;

    /**
     * The effective permissions (keys of PermissionCatalog), in the order of the catalog.
     *
     * @return list<string>
     */
    public function permissions(): array;

    public function hasPermission(string $permission): bool;

    /**
     * The roles of the staff member, id => name, by name.
     *
     * @return array<string, string>
     */
    public function roles(): array;
}
