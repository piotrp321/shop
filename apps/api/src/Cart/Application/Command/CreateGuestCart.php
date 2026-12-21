<?php

declare(strict_types=1);

namespace App\Cart\Application\Command;

/**
 * A new guest cart with a random id: empty, or holding one line when the variant and the quantity are given (the
 * first addition made in the same step).
 */
final readonly class CreateGuestCart
{
    public function __construct(
        public ?string $variantId = null,
        public ?int $quantity = null,
    ) {
    }
}
