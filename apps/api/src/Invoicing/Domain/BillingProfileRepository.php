<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The one set of remembered billing details of each customer (`sub` of the token of the `shop` realm). Every write
 * carries the moment it stands for (an order: its placement; the account: now) and changes the set only when it is
 * not older than the last write, removal included, so an event processed late does not undo a newer order or a
 * change or removal in the account (docs/features/invoicing/spec.md, F4). Moments are whole seconds: in a tie the
 * account wins over an order, so a removal right after the placement stays.
 */
interface BillingProfileRepository
{
    public function find(string $customerId): ?BillingProfile;

    /** A change in the account: wins over a write of the same moment. */
    public function remember(string $customerId, BillingProfile $profile, \DateTimeImmutable $at): void;

    /** The details of an order placed at `$placedAt`: change the set only when it is older than the placement. */
    public function rememberOrder(string $customerId, BillingProfile $profile, \DateTimeImmutable $placedAt): void;

    public function forget(string $customerId, \DateTimeImmutable $at): void;

    /**
     * The customers that have details, the one checked longest ago first (BillingDetailsOfDeletedAccounts).
     *
     * @return list<string>
     */
    public function leastRecentlyChecked(int $limit): array;

    public function markChecked(string $customerId, \DateTimeImmutable $at): void;
}
