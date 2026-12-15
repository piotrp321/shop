<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A staff member authenticated by an access token of the `backoffice` realm, built on every request from the token
 * claims and the permissions read once for the request (docs/features/staff-rbac/spec.md). Only a member with at least
 * one permission, or the superadministrator, has ROLE_STAFF, which every panel route but GET /admin/me requires
 * (config/packages/security.yaml); what they may do beyond that PermissionVoter and the voters of the modules decide.
 */
final readonly class StaffUser implements UserInterface, AuthenticatedStaffMember
{
    public const string ROLE = 'ROLE_STAFF';

    /** The realm role of the superadministrator, given outside the panel. */
    public const string SUPER_ADMIN_REALM_ROLE = 'admin';

    /** @var array<string, true> */
    private array $granted;

    /** @var list<string> */
    private array $permissions;

    /**
     * @param non-empty-string      $id
     * @param list<string>          $permissions the effective permissions, ignored for the superadministrator
     * @param array<string, string> $roles       id => name, by name
     */
    public function __construct(
        private string $id,
        private string $username,
        private bool $superAdmin,
        array $permissions,
        private array $roles = [],
        private ?string $name = null,
        private ?string $email = null,
    ) {
        $this->permissions = $superAdmin ? PermissionCatalog::all() : PermissionCatalog::ordered($permissions);
        $this->granted = array_fill_keys($this->permissions, true);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function username(): string
    {
        return $this->username;
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function email(): ?string
    {
        return $this->email;
    }

    public function isSuperAdmin(): bool
    {
        return $this->superAdmin;
    }

    public function permissions(): array
    {
        return $this->permissions;
    }

    public function hasPermission(string $permission): bool
    {
        return isset($this->granted[$permission]);
    }

    public function roles(): array
    {
        return $this->roles;
    }

    public function getRoles(): array
    {
        return [] === $this->permissions ? [] : [self::ROLE];
    }

    public function getUserIdentifier(): string
    {
        return $this->id;
    }
}
