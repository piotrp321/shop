<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * Identifier of a return of an order, a UUID v7 the handler gives it. It keys the receipts of the restock and the
 * correction of the invoice of the return.
 */
final readonly class OrderReturnId
{
    private function __construct(private string $value)
    {
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function fromString(string $value): self
    {
        return new self(UuidFormat::normalise($value, 'OrderReturnId'));
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
