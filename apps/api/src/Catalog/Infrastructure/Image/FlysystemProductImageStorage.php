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

    public function __construct(
        private FilesystemOperator $filesystem,
        private int $maxBytes,
        private int $maxPixels,
    ) {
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
        if (!self::endsWhereTheImageEnds($contents, $type)) {
            throw InvalidImage::trailingData();
        }

        $key = \sprintf('originals/%s.%s', hash('sha256', $contents), $type->value);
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
        $this->filesystem->deleteDirectory('originals');
    }

    /**
     * Whether nothing follows the end of the image (docs/features/identity-hardening/spec.md, D13): a file with a script or
     * an archive appended after the image is refused. JPEG ends with the marker EOI, PNG with the chunk IEND, WebP where
     * its RIFF size says, AVIF and HEIC (ISO BMFF) where their top-level boxes end.
     */
    private static function endsWhereTheImageEnds(string $contents, OriginalImageType $type): bool
    {
        $length = \strlen($contents);

        return match ($type) {
            OriginalImageType::Jpg => str_ends_with($contents, "\xFF\xD9"),
            OriginalImageType::Png => str_ends_with($contents, "\0\0\0\0IEND\xAE\x42\x60\x82"),
            OriginalImageType::Webp => $length >= 12 && self::unsigned('V', $contents, 4) + 8 === $length,
            OriginalImageType::Avif, OriginalImageType::Heic => self::boxesEndAt($contents, $length),
        };
    }

    private static function boxesEndAt(string $contents, int $length): bool
    {
        $offset = 0;
        while ($offset < $length) {
            if ($length - $offset < 8) {
                return false;
            }
            $size = self::unsigned('N', $contents, $offset);
            if (1 === $size) {
                if ($length - $offset < 16) {
                    return false;
                }
                $size = self::unsigned('J', $contents, $offset + 8);
            } elseif (0 === $size) {
                // The last box runs to the end of the file.
                return true;
            }
            if ($size < 8) {
                return false;
            }
            $offset += $size;
        }

        return $offset === $length;
    }

    /** The unsigned integer of the given unpack() format at the offset; the caller checks the length first. */
    private static function unsigned(string $format, string $contents, int $offset): int
    {
        $value = unpack($format, $contents, $offset);
        if (false === $value || !\is_int($value[1] ?? null)) {
            throw new \LogicException('The bytes of the integer are missing.');
        }

        return $value[1];
    }
}
