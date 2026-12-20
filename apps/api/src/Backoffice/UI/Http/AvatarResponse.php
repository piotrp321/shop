<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarView;

final readonly class AvatarResponse
{
    public function __construct(
        public string $url,
        public string $url2x,
    ) {
    }

    public static function of(AvatarView $view): self
    {
        return new self($view->url, $view->url2x);
    }
}
