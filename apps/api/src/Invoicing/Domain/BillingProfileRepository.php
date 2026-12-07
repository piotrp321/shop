<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The one set of remembered billing details of each customer (`sub` of the token of the `shop` realm). Every write
 * carries the moment it stands for (an order: its placement; the account: now) and changes the set only when it is
 * not older than the last write, removal included, so an event processed late does not undo a newer order or a
 * change or removal in the account (docs/features/invoicing/spec.md, F4).
 */
interface BillingProfileRepository
{
    public function find(string $customerId): ?BillingProfile;

    public function remember(string $customerId, BillingProfile $profile, \DateTimeImmutable $at): void;

    public function forget(string $customerId, \DateTimeImmutable $at): void;
}
