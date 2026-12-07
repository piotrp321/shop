<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * Removes every document of the orders (the demo data); the remembered billing details of the accounts stay, like the
 * accounts themselves.
 */
interface InvoicingReset
{
    public function reset(): void;
}
