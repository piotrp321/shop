<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Port\StaffAccessReset;
use App\Backoffice\Application\Port\StaffAccounts;
use Psr\Clock\ClockInterface;

/**
 * The access of the demo staff (docs/features/staff-rbac/spec.md, "Dane demo"): the default roles and the roles of the
 * accounts of the realm file. admin and test-admin are superadministrators (the realm role admin) and get no rows. An
 * account missing in Keycloak (in the cluster only the test accounts exist) is skipped.
 */
final readonly class DemoStaffAccessSeeder
{
    /** Login => the roles of the account. */
    public const array ASSIGNMENTS = [
        'support' => [DefaultStaffRoles::CUSTOMER_SERVICE],
        'test-support' => [DefaultStaffRoles::CUSTOMER_SERVICE],
        'totp-setup' => [DefaultStaffRoles::CUSTOMER_SERVICE],
        'totp-target' => [DefaultStaffRoles::CUSTOMER_SERVICE],
        'password-reset' => [DefaultStaffRoles::CUSTOMER_SERVICE],
        'warehouse' => [DefaultStaffRoles::WAREHOUSE],
        'test-warehouse' => [DefaultStaffRoles::WAREHOUSE],
        'marketing' => [DefaultStaffRoles::MARKETING],
        'test-marketing' => [DefaultStaffRoles::MARKETING],
    ];

    public function __construct(
        private StaffAccessReset $reset,
        private StaffAccessStore $store,
        private StaffAccounts $accounts,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{roles: int, assigned: int} the roles created and the accounts given roles
     */
    public function seed(): array
    {
        $now = $this->clock->now();
        // Keycloak is asked before anything is removed, so its failure changes nothing.
        $assignments = [];
        foreach ($this->accounts->directory() as $person) {
            if (isset(self::ASSIGNMENTS[$person->username])) {
                $assignments[$person->id] = self::ASSIGNMENTS[$person->username];
            }
        }
        $this->reset->reset(function () use ($assignments, $now): void {
            foreach (DefaultStaffRoles::all() as $id => $role) {
                $this->store->insertRole(new Role($id, $role['name'], $role['description'], $role['permissions'], 0, $now, $now));
            }
            foreach ($assignments as $staffId => $roles) {
                $this->store->saveAccess(new StaffAccess($staffId, $roles, [], 0), $now);
            }
        });
        $assigned = \count($assignments);

        return ['roles' => \count(DefaultStaffRoles::all()), 'assigned' => $assigned];
    }
}
