<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Application\View\SavedAddressView;

/**
 * The address book of a customer account (Customer), read for the card of the customer in the panel: the current
 * addresses of the account, unlike the copies in its orders.
 */
interface SavedAddresses
{
    /**
     * @return list<SavedAddressView> the default first, then the oldest first; none for an account without a book
     */
    public function of(string $customerId): array;
}
