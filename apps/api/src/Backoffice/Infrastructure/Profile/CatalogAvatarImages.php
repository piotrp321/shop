<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Profile;

use App\Backoffice\Application\Profile\AvatarImages;
use App\Backoffice\Application\Profile\AvatarStorageUnavailable;
use App\Backoffice\Application\Profile\AvatarView;
use App\Catalog\Application\Image\ImageFormat;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Port\ProductImageStorageUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The avatars on the image mechanism of Catalog (its Application ports, like the banners of Content): the same checks
 * of the upload and the same signed imgproxy addresses, but an own storage instance writing under `avatars/`, so no
 * product write can name an avatar and the purge of the product originals never removes one.
 */
final readonly class CatalogAvatarImages implements AvatarImages
{
    public function __construct(
        #[Autowire(service: 'app.avatar_image_storage')] private ProductImageStorage $storage,
        private ImageUrlGenerator $urls,
    ) {
    }

    public function store(string $contents): string
    {
        try {
            return $this->storage->store($contents);
        } catch (ProductImageStorageUnavailable $e) {
            throw new AvatarStorageUnavailable('The image storage is unavailable.', previous: $e);
        }
    }

    public function view(string $key): AvatarView
    {
        [$width, $width2x] = ImageSize::Avatar->widths();

        return new AvatarView(
            $this->urls->url($key, ImageSize::Avatar, $width, ImageFormat::Webp),
            $this->urls->url($key, ImageSize::Avatar, $width2x, ImageFormat::Webp),
        );
    }
}
