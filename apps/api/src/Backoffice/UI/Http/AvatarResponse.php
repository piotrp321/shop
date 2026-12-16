<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The signed imgproxy addresses of an avatar of a staff member, square WebP.')]
final readonly class AvatarResponse
{
    public function __construct(
        #[OA\Property(description: '96 px square.', example: 'https://images.example.com/sig/rs:fill:96:96/g:sm/czM6Ly9pbWFnZXMvYXZhdGFycy9hYmM.webp')]
        public string $url,
        #[OA\Property(description: '192 px square, for dense screens.', example: 'https://images.example.com/sig/rs:fill:192:192/g:sm/czM6Ly9pbWFnZXMvYXZhdGFycy9hYmM.webp')]
        public string $url2x,
    ) {
    }

    public static function of(AvatarView $view): self
    {
        return new self($view->url, $view->url2x);
    }
}
