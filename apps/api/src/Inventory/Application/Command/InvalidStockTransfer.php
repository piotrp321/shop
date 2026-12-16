<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A transfer names a warehouse or a variant that does not exist. The controller puts the message at the field.
 */
final class InvalidStockTransfer extends \DomainException implements InvalidInput
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function unknownWarehouse(string $field): self
    {
        return new self('Magazyn nie istnieje.', $field);
    }

    public static function unknownVariant(int $index): self
    {
        return new self('Wariant nie istnieje.', \sprintf('lines[%d].variantId', $index));
    }
}
