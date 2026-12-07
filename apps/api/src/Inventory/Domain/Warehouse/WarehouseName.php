<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

use App\Shared\Domain\Text;

/**
 * The name of a warehouse by the rule of texts (Text): one line, 1 to 100 characters once trimmed.
 */
final readonly class WarehouseName
{
    public const int MAX_LENGTH = 100;

    private function __construct(private string $value)
    {
    }

    /**
     * @throws InvalidWarehouse
     */
    public static function fromString(string $value): self
    {
        if (Text::hasForbiddenCharacters($value)) {
            throw InvalidWarehouse::name();
        }
        $trimmed = Text::normalize($value);
        if ('' === $trimmed || Text::length($trimmed) > self::MAX_LENGTH) {
            throw InvalidWarehouse::name();
        }

        return new self($trimmed);
    }

    public function toString(): string
    {
        return $this->value;
    }
}
