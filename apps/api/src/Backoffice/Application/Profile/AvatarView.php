<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Profile;

/** The signed addresses of an avatar: 96 px and, for dense screens, 192 px squares. */
final readonly class AvatarView
{
    public function __construct(public string $url, public string $url2x)
    {
    }
}
