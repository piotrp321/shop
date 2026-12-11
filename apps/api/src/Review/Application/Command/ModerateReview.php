<?php

declare(strict_types=1);

namespace App\Review\Application\Command;

/**
 * A staff member approves or rejects a review they saw at expectedVersion.
 */
final readonly class ModerateReview
{
    public function __construct(
        public string $reviewId,
        public int $expectedVersion,
        public bool $approve,
        public string $staffId,
    ) {
    }
}
