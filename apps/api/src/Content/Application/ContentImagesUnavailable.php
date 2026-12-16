<?php

declare(strict_types=1);

namespace App\Content\Application;

use App\Shared\Domain\Exception\Unavailable;

/**
 * The image storage cannot be reached: a transient failure of the infrastructure (a 503), not a rejected key.
 */
final class ContentImagesUnavailable extends \RuntimeException implements Unavailable
{
    public static function because(\Throwable $previous): self
    {
        return new self('The image storage is unavailable.', 0, $previous);
    }
}
