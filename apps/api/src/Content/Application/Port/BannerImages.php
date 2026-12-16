<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

use App\Content\Application\ContentImagesUnavailable;
use App\Content\Application\Query\ImageData;

/**
 * The photos of the banners: the originals of the catalog images (one upload for every image of the shop, the key
 * `originals/<sha>.<extension>`) and the signed addresses of their variants. The adapter calls Catalog.
 */
interface BannerImages
{
    /**
     * Whether an original with the key is stored.
     *
     * @throws ContentImagesUnavailable
     */
    public function exists(string $key): bool;

    /**
     * Stores an original (the demo seed) and returns its key.
     *
     * @throws ContentImagesUnavailable
     */
    public function store(string $contents): string;

    /**
     * The image in the size of the banner (4:5, widths 320, 480 and 768).
     */
    public function banner(string $key, string $alt): ImageData;

    /**
     * The image in the size of the preview of the panel.
     */
    public function thumbnail(string $key, string $alt): ImageData;
}
