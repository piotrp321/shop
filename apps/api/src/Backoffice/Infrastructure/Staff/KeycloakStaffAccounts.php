<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Staff;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffAccountPage;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Application\Staff\StaffPerson;
use App\Backoffice\Infrastructure\Security\StaffUser;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The staff accounts in the realm backoffice of Keycloak (docs/features/admin-totp/spec.md, "API"). The state of TOTP is
 * the field `totp` of the full representation of an account; the superadministrator and the exemption come from the effective
 * realm roles (the Job keycloak-config keeps totp-exempt out of composite roles and groups, so effective is direct);
 * a test account is a member of the group panel-test-accounts. The ids of Keycloak are UUIDs: any other id is an
 * unknown account, never a part of a path.
 */
final readonly class KeycloakStaffAccounts implements StaffAccounts
{
    public const string EXEMPT_ROLE = 'totp-exempt';
    public const string TEST_GROUP = 'panel-test-accounts';
    private const string CONFIGURE_TOTP = 'CONFIGURE_TOTP';
    /** More than the group may have: the Job keycloak-config keeps it to the four test accounts. */
    private const int TEST_GROUP_MAX = 100;
    /** The accounts of the realm are read in pages of this size. */
    private const int PAGE = 100;

    public function __construct(
        private KeycloakRealmApi $api,
    ) {
    }

    public function page(?string $search, int $first, int $max): StaffAccountPage
    {
        // Keycloak matches the start of a word unless the search is *infix*; its operators * and " are no part of a search.
        $search = null === $search ? '' : str_replace(['*', '"'], '', $search);
        $filter = '' === $search ? [] : ['search' => '*'.$search.'*'];
        [$users, $total] = $this->api->readAll([
            $this->api->send('GET', '/users', ['query' => [...$filter, 'briefRepresentation' => 'false', 'first' => $first, 'max' => $max]]),
            $this->api->send('GET', '/users/count', ['query' => $filter]),
        ]);
        if (!\is_int($total)) {
            throw new StaffDirectoryUnavailable('Keycloak gave no count of the accounts.');
        }
        $users = self::list($users);
        $roles = $this->api->readAll(array_map(fn (array $user): ResponseInterface => $this->sendRolesOf(self::id($user)), $users));
        $tests = $this->testAccountIds();

        $items = [];
        foreach ($users as $i => $user) {
            $items[] = self::account($user, self::list($roles[$i]), $tests);
        }

        return new StaffAccountPage($items, $total);
    }

    public function find(string $id): StaffAccount
    {
        [$user, $roles] = $this->api->readAll([
            $this->api->send('GET', '/users/'.self::path($id)),
            $this->sendRolesOf($id),
        ], self::notFound(...));

        return self::account(self::staffUser($user), self::list($roles), $this->testAccountIds());
    }

    public function directory(): array
    {
        $people = [];
        $first = 0;
        do {
            $users = self::list($this->api->call('GET', '/users', ['query' => ['briefRepresentation' => 'true', 'first' => $first, 'max' => self::PAGE]]));
            foreach ($users as $user) {
                $username = self::text($user['username'] ?? null);
                if (null === $username || str_starts_with($username, 'service-account-')) {
                    continue;
                }
                $people[] = new StaffPerson(
                    self::id($user),
                    $username,
                    self::text($user['firstName'] ?? null),
                    self::text($user['lastName'] ?? null),
                    self::text($user['email'] ?? null),
                    true === ($user['enabled'] ?? null),
                );
            }
            $first += self::PAGE;
        } while (self::PAGE === \count($users));

        return $people;
    }

    public function superAdminIds(): array
    {
        $ids = [];
        $first = 0;
        do {
            $users = self::list($this->api->call('GET', '/roles/'.StaffUser::SUPER_ADMIN_REALM_ROLE.'/users', ['query' => ['briefRepresentation' => 'true', 'first' => $first, 'max' => self::PAGE]]));
            foreach ($users as $user) {
                $ids[] = self::id($user);
            }
            $first += self::PAGE;
        } while (self::PAGE === \count($users));

        return $ids;
    }

    public function grantTotpExemption(string $id): void
    {
        $this->staffAccount($id);
        try {
            $this->api->call('POST', '/users/'.self::path($id).'/role-mappings/realm', ['json' => [$this->exemptRole()]], self::notFound(...));
        } catch (StaffDirectoryUnavailable $e) {
            // Another grant at the same time mapped the role first, and Keycloak refuses the same mapping again.
            $direct = self::list($this->api->call('GET', '/users/'.self::path($id).'/role-mappings/realm', onNotFound: self::notFound(...)));
            \in_array(self::EXEMPT_ROLE, array_column($direct, 'name'), true) || throw $e;
        }
    }

    public function revokeTotpExemption(string $id): void
    {
        $this->staffAccount($id);
        $this->api->call('DELETE', '/users/'.self::path($id).'/role-mappings/realm', ['json' => [$this->exemptRole()]], self::notFound(...));
    }

    public function removeTotp(string $id): void
    {
        $this->staffAccount($id);
        $credentials = self::list($this->api->call('GET', '/users/'.self::path($id).'/credentials', onNotFound: self::notFound(...)));
        $removals = [];
        foreach ($credentials as $credential) {
            if ('otp' === ($credential['type'] ?? null) && \is_string($credential['id'] ?? null)) {
                $removals[] = $this->api->send('DELETE', '/users/'.self::path($id).'/credentials/'.rawurlencode($credential['id']));
            }
        }
        // A credential removed meanwhile by another reset is removed.
        $this->api->readAll($removals, static fn (): null => null);
    }

    public function endSessionsOf(string $id): void
    {
        $this->api->call('POST', '/users/'.self::path($id).'/logout', onNotFound: self::notFound(...));
    }

    public function clearPendingTotpSetup(?string $id): void
    {
        if (null !== $id) {
            $user = $this->staffAccount($id);
            $actions = \is_array($user['requiredActions'] ?? null) ? $user['requiredActions'] : [];
            if (\in_array(self::CONFIGURE_TOTP, $actions, true)) {
                // The whole representation as read, so no other field of the account changes.
                $user['requiredActions'] = array_values(array_filter($actions, static fn (mixed $action): bool => self::CONFIGURE_TOTP !== $action));
                $this->api->call('PUT', '/users/'.self::path($id), ['json' => $user], self::notFound(...));
            }

            return;
        }
        $first = 0;
        do {
            $users = self::list($this->api->call('GET', '/users', ['query' => ['briefRepresentation' => 'false', 'first' => $first, 'max' => self::PAGE]]));
            foreach ($users as $user) {
                $actions = \is_array($user['requiredActions'] ?? null) ? $user['requiredActions'] : [];
                if (!\in_array(self::CONFIGURE_TOTP, $actions, true)) {
                    continue;
                }
                // The whole representation as read; an account removed meanwhile has nothing to clear.
                $user['requiredActions'] = array_values(array_filter($actions, static fn (mixed $action): bool => self::CONFIGURE_TOTP !== $action));
                $this->api->call('PUT', '/users/'.self::path(self::id($user)), ['json' => $user], static fn (): null => null);
            }
            $first += self::PAGE;
        } while (self::PAGE === \count($users));
    }

    /**
     * The account read, so that an operation never acts on the service account of a client (no staff account).
     *
     * @return array<mixed>
     */
    private function staffAccount(string $id): array
    {
        return self::staffUser($this->api->call('GET', '/users/'.self::path($id), onNotFound: self::notFound(...)));
    }

    /**
     * @return array<mixed>
     */
    private static function staffUser(mixed $user): array
    {
        \is_array($user) || throw new StaffDirectoryUnavailable('Keycloak gave no account.');

        // Keycloak names the user of a client's service account service-account-<client> (and leaves it out of a search), but
        // the representation of one account does not say it is one.
        return str_starts_with(self::text($user['username'] ?? null) ?? '', 'service-account-') ? self::notFound() : $user;
    }

    private function sendRolesOf(string $id): ResponseInterface
    {
        return $this->api->send('GET', '/users/'.self::path($id).'/role-mappings/realm/composite', ['query' => ['briefRepresentation' => 'true']]);
    }

    /**
     * @return list<string>
     */
    private function testAccountIds(): array
    {
        $group = $this->api->call('GET', '/group-by-path/'.self::TEST_GROUP, onNotFound: static fn (): null => null);
        if (!\is_array($group) || !\is_string($group['id'] ?? null)) {
            return [];
        }
        $members = $this->api->call('GET', '/groups/'.rawurlencode($group['id']).'/members', [
            'query' => ['briefRepresentation' => 'true', 'max' => self::TEST_GROUP_MAX],
        ]);

        return array_map(self::id(...), self::list($members));
    }

    /**
     * @return array<string, mixed>
     */
    private function exemptRole(): array
    {
        $role = $this->api->call('GET', '/roles/'.self::EXEMPT_ROLE);
        if (!\is_array($role) || !\is_string($role['id'] ?? null)) {
            throw new StaffDirectoryUnavailable('Keycloak gave no role '.self::EXEMPT_ROLE.'.');
        }

        return ['id' => $role['id'], 'name' => self::EXEMPT_ROLE];
    }

    /**
     * @param array<mixed>       $user
     * @param list<array<mixed>> $roles
     * @param list<string>       $testAccounts
     */
    private static function account(array $user, array $roles, array $testAccounts): StaffAccount
    {
        $names = array_values(array_filter(array_map(static fn (array $role): mixed => $role['name'] ?? null, $roles), \is_string(...)));
        $id = self::id($user);
        $username = $user['username'] ?? null;
        \is_string($username) || throw new StaffDirectoryUnavailable('Keycloak gave an account without a username.');

        return new StaffAccount(
            $id,
            $username,
            self::text($user['firstName'] ?? null),
            self::text($user['lastName'] ?? null),
            self::text($user['email'] ?? null),
            true === ($user['enabled'] ?? null),
            \in_array(StaffUser::SUPER_ADMIN_REALM_ROLE, $names, true),
            true === ($user['totp'] ?? null),
            \in_array(self::EXEMPT_ROLE, $names, true),
            \in_array($id, $testAccounts, true),
        );
    }

    /**
     * @return list<array<mixed>>
     */
    private static function list(mixed $json): array
    {
        if (!\is_array($json) || !array_is_list($json)) {
            throw new StaffDirectoryUnavailable('Keycloak gave no list.');
        }

        return array_values(array_filter($json, \is_array(...)));
    }

    /**
     * @param array<mixed> $user
     */
    private static function id(array $user): string
    {
        $id = $user['id'] ?? null;

        return \is_string($id) ? $id : throw new StaffDirectoryUnavailable('Keycloak gave an account without an id.');
    }

    private static function text(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }

    private static function path(string $id): string
    {
        return Uuid::isValid($id) ? $id : throw new StaffAccountNotFound();
    }

    private static function notFound(): never
    {
        throw new StaffAccountNotFound();
    }
}
