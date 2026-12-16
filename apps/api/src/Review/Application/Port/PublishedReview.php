<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * A review shown in the store.
 */
final readonly class PublishedReview
{
    public function __construct(
        public string $id,
        public string $authorName,
        public int $rating,
        public ?string $body,
        public \DateTimeImmutable $publishedAt,
    ) {
    }
}
