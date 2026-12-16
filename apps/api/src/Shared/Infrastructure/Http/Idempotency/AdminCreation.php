<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Idempotency;

/**
 * The object of a creation with an Idempotency-Key: created by this request (201) or by an earlier one with the same
 * key and request (200).
 */
final readonly class AdminCreation
{
    public function __construct(
        public string $id,
        public bool $created,
    ) {
    }
}
