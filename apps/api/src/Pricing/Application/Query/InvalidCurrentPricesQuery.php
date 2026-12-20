<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The query names no variant, too many, or something that is not a variant id (or a product id in the map). The message never contains the
 * submitted value.
 */
final class InvalidCurrentPricesQuery extends \DomainException implements InvalidInput
{
    public static function variantCountOutOfRange(): self
    {
        return new self(\sprintf('Between 1 and %d variants must be given.', GetCurrentPrices::MAX_VARIANTS));
    }

    public static function notAVariantId(): self
    {
        return new self('A variant id must be a UUID.');
    }

    public static function notAProductId(): self
    {
        return new self('A product id must be a UUID.');
    }
}
