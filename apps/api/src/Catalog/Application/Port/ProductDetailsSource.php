<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The data of the product page, read straight from the Catalog tables, also of a draft (`published` false).
 */
interface ProductDetailsSource
{
    /**
     * @return array{
     *     id: string,
     *     publicId: int,
     *     name: string,
     *     shortDescription: string,
     *     brand: string,
     *     description: string,
     *     parameters: list<array{name: string, value: string}>,
     *     breadcrumb: list<array{id: string, name: string, slug: string}>,
     *     images: list<array{key: string, alt: string}>,
     *     axes: list<string>,
     *     variants: list<array{id: string, values: list<string>, sku: string, ean: string}>,
     *     published: bool
     * }|null null when no product has the number; breadcrumb from the root to the main category, images and
     *        variants in position order
     */
    public function byPublicId(int $publicId): ?array;

    /**
     * The id (UUID) of the published product of the number, by one indexed read; null for a draft and an unknown number.
     */
    public function publishedIdByPublicId(int $publicId): ?string;
}
