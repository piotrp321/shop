<?php

declare(strict_types=1);

namespace App\Content\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A value of the editable content of the store breaks a rule. The field names the place of the value in a request (the
 * HTTP layer shows the message at that field); the message is Polish text for the staff member, without the value.
 */
final class InvalidContent extends \DomainException implements InvalidInput
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
