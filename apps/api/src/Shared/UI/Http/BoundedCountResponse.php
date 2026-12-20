<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use App\Shared\Domain\BoundedCount;

/**
 * The `total` of the first page of the lists of the panel, as the schema BoundedCountResponse: the rows the filters
 * match, counted up to a limit so that the cost does not grow with the table.
 */
final readonly class BoundedCountResponse
{
    public function __construct(
        public int $value,
        public bool $capped,
    ) {
    }

    public static function of(BoundedCount $count): self
    {
        return new self($count->value, $count->capped);
    }

    public static function ofNullable(?BoundedCount $count): ?self
    {
        return null === $count ? null : self::of($count);
    }
}
