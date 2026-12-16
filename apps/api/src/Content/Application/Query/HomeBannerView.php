<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

/**
 * A visible banner as the store shows it: no window, no version, the photo in the size of the banner.
 */
final readonly class HomeBannerView
{
    public function __construct(
        public string $id,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public ImageData $image,
    ) {
    }
}
