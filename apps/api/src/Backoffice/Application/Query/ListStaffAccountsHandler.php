<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountViewPage;
use App\Backoffice\Application\Staff\StaffAccountViews;
use App\Backoffice\Application\Staff\StaffListFilter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Filters and sorts every account of the realm in memory: Keycloak filters neither by the roles of Shop nor by the state
 * of TOTP. The cost grows with the number of accounts (docs/features/staff-admin/spec.md, "Pomiar").
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListStaffAccountsHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffPermissionsSource $permissions,
        private StaffAccountViews $views,
    ) {
    }

    public function __invoke(ListStaffAccounts $query): StaffAccountViewPage
    {
        $accounts = $this->accounts->all();
        $sets = $this->permissions->ofMany(array_map(static fn (StaffAccount $account): string => $account->id, $accounts));
        $filter = $query->filter;
        $matching = array_values(array_filter($accounts, static fn (StaffAccount $account): bool => self::matches($account, $sets[$account->id], $filter)));
        self::sort($matching, $filter->sort);
        $items = \array_slice($matching, ($query->page - 1) * $query->perPage, $query->perPage);

        return new StaffAccountViewPage($this->views->of($items, $query->actor, $sets), \count($matching));
    }

    private static function matches(StaffAccount $account, StaffPermissionSet $set, StaffListFilter $filter): bool
    {
        if (null !== $filter->status && ($account->enabled ? StaffListFilter::STATUS_ACTIVE : StaffListFilter::STATUS_INACTIVE) !== $filter->status) {
            return false;
        }
        if (null !== $filter->totp && StaffListFilter::totpOf($account) !== $filter->totp) {
            return false;
        }
        // A superadministrator has no roles of Shop.
        if (null !== $filter->roleId && ($account->superAdmin || !\array_key_exists($filter->roleId, $set->roles))) {
            return false;
        }
        if (null === $filter->search) {
            return true;
        }
        $term = mb_strtolower($filter->search);
        foreach ([$account->username, $account->firstName, $account->lastName, $account->email] as $text) {
            if (null !== $text && str_contains(mb_strtolower($text), $term)) {
                return true;
            }
        }

        return false;
    }

    /**
     * By the last name, the first name and the username in the Polish order (an account without a last name last), or
     * by the username; the username breaks every tie.
     *
     * @param list<StaffAccount> $accounts
     */
    private static function sort(array &$accounts, string $sort): void
    {
        $collator = new \Collator('pl_PL');
        $descending = str_starts_with($sort, '-');
        $byLastName = StaffListFilter::SORT_LAST_NAME === ltrim($sort, '-');
        usort($accounts, static function (StaffAccount $a, StaffAccount $b) use ($collator, $descending, $byLastName): int {
            $order = 0;
            if ($byLastName) {
                $order = (null === $a->lastName) <=> (null === $b->lastName);
                if (0 !== $order) {
                    return $order;
                }
                $order = (int) $collator->compare($a->lastName ?? '', $b->lastName ?? '');
                $order = 0 !== $order ? $order : (int) $collator->compare($a->firstName ?? '', $b->firstName ?? '');
            }
            $order = 0 !== $order ? $order : strcmp($a->username, $b->username);

            return $descending ? -$order : $order;
        });
    }
}
