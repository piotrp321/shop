<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The personal data of the real orders (docs/features/privacy/spec.md): what the retention removes.
 */
interface OrderPersonalData
{
    /**
     * Replaces the contact and the address (Contact::ANONYMIZED) of at most $limit real orders (demo = false) placed
     * before $placedBefore that still have them, oldest first by (placed_at, id), and of the customers of the panel
     * whose contact is a copy of one of them; raises the version of each order. One transaction; an order locked by
     * another one is left for the next call.
     *
     * @return int the orders anonymized
     */
    public function anonymizePlacedBefore(\DateTimeImmutable $placedBefore, int $limit): int;

    /**
     * Clears the description of at most $limit return and complaint requests of real orders (demo = false) submitted
     * before $submittedBefore that still have one, oldest first by (submitted_at, id), and replaces the fingerprint of
     * their submission (a hash of the description); raises the version of each request. One transaction; a request
     * locked by another one is left for the next call.
     *
     * @return int the requests cleared
     */
    public function clearRequestDescriptionsSubmittedBefore(\DateTimeImmutable $submittedBefore, int $limit): int;
}
