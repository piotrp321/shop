<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Shared\Domain\Exception\Unavailable;

/**
 * The mail transport did not take the email of a document: a 503 for a staff member who sends it again, a retry for
 * the worker that sends it after the issue.
 */
final class InvoiceMailFailed extends \RuntimeException implements Unavailable
{
}
