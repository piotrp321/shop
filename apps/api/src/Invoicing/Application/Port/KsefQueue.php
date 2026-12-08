<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\InvoiceId;

/**
 * The messages of KSeF, written in the transaction of the caller, so they go with the state that needs them.
 */
interface KsefQueue
{
    public function submit(InvoiceId $id): void;

    /**
     * A check of the state of a sent document after the time KSeF needs for it.
     */
    public function checkStatus(InvoiceId $id): void;
}
