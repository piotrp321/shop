<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * Identifier of a return or complaint request of a customer (docs/features/post-sale/spec.md), a UUID v7 the handler
 * gives it.
 */
final readonly class ReturnRequestId
{
    private function __construct(private string $value)
    {
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function fromString(string $value): self
    {
        return new self(UuidFormat::normalise($value, 'ReturnRequestId'));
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
