<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

/**
 * The category of a catalog promotion (decision R1): Catalog's id, kept by Pricing as a reference only.
 */
final readonly class CategoryId
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private function __construct(private string $value)
    {
    }

    /**
     * @throws \InvalidArgumentException when it is not a UUID
     */
    public static function fromString(string $value): self
    {
        $value = strtolower($value);
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw new \InvalidArgumentException('A category id is a UUID.');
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
