<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * The personal data on the documents of the real orders (docs/features/invoicing/spec.md, D10): what the retention
 * removes.
 */
interface InvoicePersonalData
{
    /**
     * Replaces the copy of the buyer with a removed one and clears the NIP and the address for the e-mail of at most
     * $limit documents of real orders (demo = false) placed before $placedBefore that still have them, oldest first
     * by (order_placed_at, id); raises the version of each. One transaction; a document locked by a command on its
     * order is left for the next call.
     *
     * @return int the documents anonymized
     */
    public function anonymizePlacedBefore(\DateTimeImmutable $placedBefore, int $limit): int;
}
