<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Port\ProductDetailsSource;

/**
 * Returns one published product with the given images and counts the reads.
 */
final class FakeProductDetailsSource implements ProductDetailsSource
{
    public int $reads = 0;

    /**
     * @param list<array{key: string, alt: string}> $images
     */
    public function __construct(private readonly array $images)
    {
    }

    public function byPublicId(int $publicId): array
    {
        ++$this->reads;

        return [
            'id' => '0192f0c4-7c1a-7c4e-9a6e-000000000010',
            'publicId' => $publicId,
            'name' => 'Buty',
            'shortDescription' => '',
            'brand' => '',
            'description' => '',
            'parameters' => [],
            'breadcrumb' => [],
            'images' => $this->images,
            'axes' => [],
            'variants' => [['id' => 'c0000000-0000-4000-8000-000000000001', 'values' => [], 'sku' => '', 'ean' => '']],
            'published' => true,
        ];
    }

    public function publishedIdByPublicId(int $publicId): string
    {
        return $this->byPublicId($publicId)['id'];
    }
}
