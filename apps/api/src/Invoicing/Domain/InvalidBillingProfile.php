<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Remembered billing details that break a rule of the billing details of an order (docs/features/invoicing/spec.md,
 * F1, F4): the field it concerns and the Polish message of Ordering, without the submitted value.
 */
final class InvalidBillingProfile extends \DomainException implements InvalidInput
{
    private function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function at(string $field, string $message): self
    {
        return new self($field, $message);
    }
}
