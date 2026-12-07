<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

/**
 * The code of a warehouse: 1 to 20 characters A–Z, 0–9 and "-", kept in capitals (a code typed in small letters is
 * the same code). Unique and never changed: it names the warehouse to people and in files.
 */
final readonly class WarehouseCode
{
    public const int MAX_LENGTH = 20;
    public const string PATTERN = '/^[A-Z0-9-]{1,20}$/D';

    private function __construct(private string $value)
    {
    }

    /**
     * @throws InvalidWarehouse
     */
    public static function fromString(string $value): self
    {
        $value = strtoupper($value);
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw InvalidWarehouse::code();
        }

        return new self($value);
    }

    public function toString(): string
    {
        return $this->value;
    }
}
