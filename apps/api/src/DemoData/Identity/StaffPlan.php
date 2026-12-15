<?php

declare(strict_types=1);

namespace App\DemoData\Identity;

use App\DemoData\Random\Prng;

/**
 * The staff of the generated data (spec: "Pracownicy"): account numbers start at 1 and the department, the roles, the
 * direct permissions and the status of an account are a function of the seed and the number only, a cycle of 500 numbers
 * (never of the number of accounts). The accounts (Keycloak), the assignments (backoffice_staff_role/_access) and every
 * actor of the history use this one plan, so a number means the same everywhere.
 *
 * A department only picks roles; the roles are those of the default roles of the shop (Backoffice DefaultStaffRoles),
 * named here by name (the ids are looked up by the loader). The generator may not depend on Backoffice, so the few
 * permissions that name an operation of the history are repeated in ROLE_GRANTS (a test compares them with the roles).
 * Nobody of the plan is a superadministrator (the realm role `admin`).
 */
final readonly class StaffPlan
{
    public const int CYCLE = 500;

    public const string ADMINISTRATOR = 'Administrator';
    public const string CUSTOMER_SERVICE = 'Obsługa klienta';
    public const string WAREHOUSE = 'Magazyn';
    public const string MARKETING = 'Marketing';
    public const string MANAGEMENT = 'Zarząd';
    public const string FINANCE = 'Finanse';
    public const string CATALOG_EDITOR = 'Redaktor katalogu';

    /** The permissions the actors of the history need. */
    public const string PRICES_CHANGE = 'pricing.prices.change';
    public const string FULFIL = 'orders.fulfil';
    public const string RESTOCK = 'orders.restock';
    public const string CANCEL = 'orders.cancel';
    public const string RETURN = 'orders.return';
    public const string REFUNDS = 'finance.refunds.manage';
    public const string MODERATE_REVIEWS = 'catalog.reviews.moderate';

    /**
     * department => [numbers in the cycle, main role, [second role, share of the department with it],
     * [direct permissions (closed), share with them], share of inactive accounts]. The cycle adds up to 500; the first
     * department is the administrators, so number 1 can do everything.
     */
    private const array DEPARTMENTS = [
        'administratorzy' => [5, self::ADMINISTRATOR, null, null, 0.0],
        'zarząd' => [5, self::MANAGEMENT, null, null, 0.04],
        'finanse' => [15, self::FINANCE, [self::MANAGEMENT, 0.2], [['customers.view', 'customers.export'], 0.1], 0.04],
        'obsługa' => [135, self::CUSTOMER_SERVICE, null, [['reports.sales.view'], 0.06], 0.04],
        'magazyny' => [270, self::WAREHOUSE, [self::CUSTOMER_SERVICE, 0.1], [['orders.view', 'orders.export'], 0.03], 0.12],
        'katalog' => [40, self::CATALOG_EDITOR, [self::MARKETING, 0.15], [['inventory.stock.view', 'inventory.stock.change'], 0.05], 0.04],
        'marketing' => [30, self::MARKETING, [self::CATALOG_EDITOR, 0.1], [['reports.sales.view'], 0.2], 0.04],
    ];

    /** The operation permissions each default role grants (the subset of DefaultStaffRoles the history uses). */
    private const array ROLE_GRANTS = [
        self::ADMINISTRATOR => [self::PRICES_CHANGE, self::FULFIL, self::RESTOCK, self::CANCEL, self::RETURN, self::REFUNDS, self::MODERATE_REVIEWS],
        self::CUSTOMER_SERVICE => [self::CANCEL, self::RETURN, self::REFUNDS],
        self::WAREHOUSE => [self::FULFIL, self::RESTOCK],
        self::MARKETING => [self::MODERATE_REVIEWS],
        self::MANAGEMENT => [],
        self::FINANCE => [self::REFUNDS],
        self::CATALOG_EDITOR => [self::PRICES_CHANGE],
    ];

    public function __construct(private string $namespace)
    {
    }

    /**
     * @param int $number the number of the account, from 1
     *
     * @throws \InvalidArgumentException for a number below 1
     */
    public function of(int $number): StaffProfile
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('The number of a staff account starts at 1.');
        }

        $position = ($number - 1) % self::CYCLE;
        foreach (self::DEPARTMENTS as $department => [$count, $main, $second, $direct, $inactive]) {
            if ($position >= $count) {
                $position -= $count;
                continue;
            }
            // Every draw is made for every number, so a rule changed in one department moves no other number.
            $prng = Prng::forPart($this->namespace, 'staff-plan', $number);
            $withSecond = $prng->chance($second[1] ?? 0.0);
            $withDirect = $prng->chance($direct[1] ?? 0.0);
            $isActive = !$prng->chance($inactive);

            return new StaffProfile(
                $department,
                $withSecond && null !== $second ? [$main, $second[0]] : [$main],
                $withDirect && null !== $direct ? $direct[0] : [],
                $isActive,
            );
        }

        throw new \LogicException('The departments of the cycle add up to the cycle.');
    }

    /**
     * Whether the staff member has the permission (of a role or direct), for the operations of ROLE_GRANTS.
     */
    public function grants(int $number, string $permission): bool
    {
        $profile = $this->of($number);
        foreach ($profile->roles as $role) {
            if (\in_array($permission, self::ROLE_GRANTS[$role], true)) {
                return true;
            }
        }

        return \in_array($permission, $profile->direct, true);
    }

    /**
     * The numbers 1 to `staff` that have every one of the permissions, ascending: the actors of an operation of the history.
     *
     * @param list<string> $permissions
     *
     * @return list<int>
     */
    public function numbersWith(int $staff, array $permissions): array
    {
        $numbers = [];
        for ($number = 1; $number <= $staff; ++$number) {
            foreach ($permissions as $permission) {
                if (!$this->grants($number, $permission)) {
                    continue 2;
                }
            }
            $numbers[] = $number;
        }

        return $numbers;
    }

    /**
     * The rule itself (departments, role shares, direct permissions, inactive shares), part of the fingerprint of the generated accounts.
     *
     * @return array<string, mixed>
     */
    public static function rule(): array
    {
        return ['departments' => self::DEPARTMENTS, 'grants' => self::ROLE_GRANTS];
    }

    /**
     * @return array<string, list<string>> role name => the operation permissions the history uses
     */
    public static function roleGrants(): array
    {
        return self::ROLE_GRANTS;
    }

    /**
     * @return list<string> the names of every role the plan uses
     */
    public static function roleNames(): array
    {
        return array_keys(self::ROLE_GRANTS);
    }
}
