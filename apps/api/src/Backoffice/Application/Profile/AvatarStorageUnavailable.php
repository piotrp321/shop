<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Profile;

use App\Shared\Domain\Exception\Unavailable;

/** The image storage (Garage) did not answer: a 503 without detail; nothing changed, the upload can be repeated. */
final class AvatarStorageUnavailable extends \RuntimeException implements Unavailable
{
}
