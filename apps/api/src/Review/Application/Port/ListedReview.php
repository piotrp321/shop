<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * A review in the list of the panel.
 */
final readonly class ListedReview
{
    public function __construct(
        public string $id,
        public string $productId,
        public string $authorName,
        public int $rating,
        public ?string $body,
        public string $status,
        public \DateTimeImmutable $submittedAt,
        public int $version,
    ) {
    }
}
