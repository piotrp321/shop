<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The returned quantities of a return break its rules (F8 of docs/features/invoicing/spec.md): a variant of no line
 * or twice, a quantity below 0 or over the ordered one, or no piece returned at all. It names the place in the list
 * (the index of the element and its field, or none for the list as a whole), so the API puts the message at that field.
 */
final class InvalidReturnQuantities extends \DomainException implements InvalidInput
{
    /**
     * @param ?int   $index the element of the list, null for the list as a whole
     * @param string $field `variantId` or `quantity` of the element, '' for the list
     */
    private function __construct(
        public readonly ?int $index,
        public readonly string $field,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function unknownVariant(int $index): self
    {
        return new self($index, 'variantId', 'Ten wariant nie należy do zamówienia.');
    }

    public static function repeatedVariant(int $index): self
    {
        return new self($index, 'variantId', 'Wariant może wystąpić na liście tylko raz.');
    }

    public static function quantity(int $index): self
    {
        return new self($index, 'quantity', 'Podaj liczbę sztuk od 0 do ilości z zamówienia.');
    }

    public static function nothingReturned(): self
    {
        return new self(null, '', 'Zwróć co najmniej jedną sztukę.');
    }
}
