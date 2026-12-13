<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

/**
 * A product in the list of the panel: its current name and its main image in the `thumbnail` size with signed URLs
 * (null for a product without images).
 */
final readonly class ProductLabel
{
    /**
     * @param array{alt: string, size: string, aspectRatio: string, variants: array<string, list<array{width: int, url: string}>>}|null $thumbnail
     */
    public function __construct(public string $name, public ?array $thumbnail)
    {
    }
}
