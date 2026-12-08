<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The id of a document (invoice or correction), a UUID in its lowercase form.
 */
final readonly class InvoiceId
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private function __construct(private string $value)
    {
    }

    /**
     * @throws \InvalidArgumentException not a lowercase UUID
     */
    public static function fromString(string $value): self
    {
        if (1 !== preg_match(self::UUID, $value)) {
            throw new \InvalidArgumentException('An invoice id is a lowercase UUID.');
        }

        return new self($value);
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
