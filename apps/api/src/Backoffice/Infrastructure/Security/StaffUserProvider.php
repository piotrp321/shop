<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Security;

use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Shared\Domain\Text;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Builds the staff member from the claims of a verified access token (the `oidc` token handler passes them as
 * attributes) and their permissions, read with one query (none for the superadministrator, the realm role `admin`).
 * Only the firewall of the panel uses it. It keeps nothing between requests: the permissions live in the StaffUser of
 * the request (docs/features/staff-rbac/spec.md, "Wymuszanie w API").
 *
 * @implements AttributesBasedUserProviderInterface<StaffUser>
 */
final readonly class StaffUserProvider implements AttributesBasedUserProviderInterface
{
    public function __construct(private StaffPermissionsSource $permissions)
    {
    }

    /**
     * @param array<array-key, mixed> $attributes
     */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): StaffUser
    {
        $username = $attributes['preferred_username'] ?? null;
        if ('' === $identifier || !\is_string($username) || '' === $username) {
            // A token without usable claims; the message is never shown to the client.
            throw new UserNotFoundException('The access token does not identify a staff member.');
        }

        $superAdmin = self::isSuperAdmin($attributes['realm_access'] ?? null);
        $set = $superAdmin ? StaffPermissionSet::none() : $this->permissions->of($identifier);

        return new StaffUser($identifier, $username, $superAdmin, $set->permissions, $set->roles, self::claim($attributes, 'name'), self::claim($attributes, 'email'));
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        // The firewall is stateless, so users are never refreshed from a session.
        throw new UnsupportedUserException('Staff members are not refreshed.');
    }

    public function supportsClass(string $class): bool
    {
        return StaffUser::class === $class;
    }

    /**
     * @param array<array-key, mixed> $attributes
     */
    private static function claim(array $attributes, string $name): ?string
    {
        $value = $attributes[$name] ?? null;

        if (!\is_string($value) || Text::hasForbiddenCharacters($value)) {
            return null;
        }
        $value = Text::normalize($value);

        return '' === $value ? null : mb_substr($value, 0, 255);
    }

    private static function isSuperAdmin(mixed $realmAccess): bool
    {
        $roles = \is_array($realmAccess) ? ($realmAccess['roles'] ?? null) : null;

        return \is_array($roles) && \in_array(StaffUser::SUPER_ADMIN_REALM_ROLE, $roles, true);
    }
}
