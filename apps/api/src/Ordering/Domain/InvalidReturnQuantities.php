<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The returned quantities of a return (or the pieces of a request of a customer) break its rules (F8 of docs/features/invoicing/spec.md): a variant of no line
 * or twice, a quantity below 0 or over the pieces still to return (ordered minus returned before), no piece returned at all,
 * or a part of a shipped order (an undelivered parcel comes back whole). It names the place in the list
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
        return new self($index, 'quantity', 'Podaj liczbę sztuk od 0 do liczby sztuk, które można jeszcze zwrócić.');
    }

    public static function undeliveredInPart(): self
    {
        return new self(null, '', 'Niedoręczona paczka wraca w całości.');
    }

    public static function nothingReturned(): self
    {
        return new self(null, '', 'Zwróć co najmniej jedną sztukę.');
    }

    /**
     * @param ?int $index the element of the list, null for a return of every piece
     */
    public static function inOpenRequest(?int $index): self
    {
        return new self($index, null === $index ? '' : 'quantity', 'Część tych sztuk jest w otwartym zgłoszeniu klienta: przyjmij je albo odrzuć zgłoszenie.');
    }

    public static function requestedQuantity(int $index): self
    {
        return new self($index, 'quantity', 'Podaj liczbę sztuk od 1 do liczby sztuk, które można jeszcze zgłosić.');
    }

    public static function nothingRequested(): self
    {
        return new self(null, '', 'Zgłoś co najmniej jedną sztukę.');
    }

    public static function overRequested(int $index): self
    {
        return new self($index, 'quantity', 'Podaj liczbę sztuk od 0 do liczby sztuk zgłoszonych w tym zgłoszeniu.');
    }
}
