<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Catalog;

use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Port\ProductImageStorageUnavailable;
use App\Catalog\Application\Query\ImageView;
use App\Content\Application\ContentImagesUnavailable;
use App\Content\Application\Port\BannerImages;
use App\Content\Application\Query\ImageData;

/**
 * The photos of the banners on the image mechanism of Catalog: the originals in the private bucket (the one upload of
 * the panel, `ProductImageStorage`) and the signed addresses of imgproxy (`ImageUrlGenerator`, the size `banner`). The
 * ports of Catalog's Application are the only thing Content takes from it here.
 */
final readonly class CatalogBannerImages implements BannerImages
{
    public function __construct(private ProductImageStorage $storage, private ImageUrlGenerator $urls)
    {
    }

    public function exists(string $key): bool
    {
        try {
            return $this->storage->exists($key);
        } catch (ProductImageStorageUnavailable $e) {
            throw ContentImagesUnavailable::because($e);
        }
    }

    public function store(string $contents): string
    {
        try {
            return $this->storage->store($contents);
        } catch (ProductImageStorageUnavailable $e) {
            throw ContentImagesUnavailable::because($e);
        }
    }

    public function banner(string $key, string $alt): ImageData
    {
        return self::data(SizedImage::view($this->urls, ImageSize::Banner, $key, $alt));
    }

    public function thumbnail(string $key, string $alt): ImageData
    {
        return self::data(SizedImage::view($this->urls, ImageSize::Thumbnail, $key, $alt));
    }

    private static function data(ImageView $view): ImageData
    {
        return new ImageData($view->alt, $view->size, $view->aspectRatio, $view->variants);
    }
}
