<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The rules of the documents of an order refuse the correction of the buyer (docs/features/invoicing/spec.md).
 */
final class BuyerNotCorrectable extends \DomainException implements InvalidInput
{
    public static function personalDataRemoved(): self
    {
        return new self('Dane osobowe nabywcy zostały usunięte, więc nie można ich skorygować.');
    }

    public static function unchanged(): self
    {
        return new self('Dane nabywcy są takie same jak na fakturze, więc korekta niczego by nie zmieniła.');
    }

    public static function nipAfterReturn(): self
    {
        return new self('Po zwrocie zamówienia nie można zmienić NIP nabywcy.');
    }
}
