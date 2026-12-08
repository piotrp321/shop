<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * A document whose amounts or lines break a rule of the documents: a bug of the caller, never input of a person.
 */
final class InvalidInvoice extends \DomainException
{
}
