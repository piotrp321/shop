<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

/**
 * A cursor of the invoice list that the list did not hand out for this sort; the HTTP layer makes it a 400 of `after`.
 */
final class InvalidBackofficeInvoiceCursor extends \InvalidArgumentException
{
}
