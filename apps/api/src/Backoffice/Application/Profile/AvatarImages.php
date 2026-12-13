<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Profile;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * The originals of the staff avatars in the private bucket (their own directory, apart from the product images and
 * their purge) and their signed addresses of imgproxy.
 */
interface AvatarImages
{
    /**
     * @return string the key of the original, following the content
     *
     * @throws InvalidInput             too large, of an unsupported type or of too high a resolution (Polish detail)
     * @throws AvatarStorageUnavailable
     */
    public function store(string $contents): string;

    public function view(string $key): AvatarView;
}
