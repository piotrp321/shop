<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Image;

use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Port\ProductImageStorageUnavailable;
use App\Catalog\Domain\Product\OriginalImageType;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;

final readonly class FlysystemProductImageStorage implements ProductImageStorage
{
    private const array MIME_TYPES = [
        'image/jpeg' => OriginalImageType::Jpg,
        'image/png' => OriginalImageType::Png,
        'image/webp' => OriginalImageType::Webp,
        'image/avif' => OriginalImageType::Avif,
        'image/heic' => OriginalImageType::Heic,
    ];

    /** The directory of the staff avatars (Backoffice), apart from the product originals and their purge. */
    public const string AVATARS = 'avatars';

    /**
     * @param string $directory `originals` for the images of products and banners, AVATARS for the staff avatars
     */
    public function __construct(
        private FilesystemOperator $filesystem,
        private int $maxBytes,
        private int $maxPixels,
        private string $directory = 'originals',
    ) {
    }

    /**
     * @throws \InvalidArgumentException the key is no key of an avatar original
     */
    public static function avatarKey(string $key): string
    {
        $extensions = implode('|', array_map(static fn (OriginalImageType $type): string => $type->value, OriginalImageType::cases()));
        if (1 !== preg_match('#^'.self::AVATARS.'/[a-f0-9]{64}\.('.$extensions.')$#D', $key)) {
            throw new \InvalidArgumentException('The avatar key is invalid.');
        }

        return $key;
    }

    public function store(string $contents): string
    {
        if (\strlen($contents) > $this->maxBytes) {
            throw InvalidImage::tooLarge();
        }

        $mime = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents);
        $type = false === $mime ? null : (self::MIME_TYPES[$mime] ?? null);
        if (null === $type) {
            throw InvalidImage::unsupportedType();
        }

        // Dimensions come from the header, the image is not decoded.
        $dimensions = @getimagesizefromstring($contents);
        if (false === $dimensions || $dimensions[0] < 1 || $dimensions[1] < 1) {
            throw InvalidImage::unreadableDimensions();
        }
        if ($dimensions[0] * $dimensions[1] > $this->maxPixels) {
            throw InvalidImage::tooManyPixels();
        }

        $key = \sprintf('%s/%s.%s', $this->directory, hash('sha256', $contents), $type->value);
        try {
            $this->filesystem->write($key, $contents);
        } catch (FilesystemException $e) {
            throw ProductImageStorageUnavailable::because($e);
        }

        return $key;
    }

    public function exists(string $key): bool
    {
        try {
            return $this->filesystem->fileExists($key);
        } catch (FilesystemException $e) {
            throw ProductImageStorageUnavailable::because($e);
        }
    }

    public function purge(): void
    {
        $this->filesystem->deleteDirectory($this->directory);
    }
}
