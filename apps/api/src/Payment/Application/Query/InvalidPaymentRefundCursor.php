<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * A cursor of the refunds of payments that no page handed out, also one of the other state (a 400 at `after`).
 */
final class InvalidPaymentRefundCursor extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The cursor of the refunds of payments is invalid.');
    }
}
