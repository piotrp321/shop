<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Variants of a returned order to put back on the stock were deleted from the catalogue, so they have no stock to
 * receive into; the staff member restocks 0 of them. The adapter knows only the ids; the handler names the lines of
 * the order (the copy of the name and the variant label from the placement).
 */
final class ReturnedVariantMissing extends \DomainException implements InvalidInput
{
    /**
     * @param non-empty-list<string> $variantIds the missing variants
     * @param list<string>           $lines      the names of their lines, "name (label)" or the name alone
     */
    public function __construct(public readonly array $variantIds, array $lines = [])
    {
        parent::__construct([] === $lines
            ? 'Części produktów nie ma już w katalogu. Przy tych pozycjach wpisz 0.'
            : \sprintf('Tych produktów nie ma już w katalogu: %s. Przy tych pozycjach wpisz 0.', implode(', ', $lines)));
    }
}
