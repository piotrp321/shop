<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

final readonly class StockListImageResponse
{
    /**
     * @param array<string, list<array{width: int, url: string}>> $variants
     */
    public function __construct(
        public string $alt,
        public array $variants,
    ) {
    }
}
