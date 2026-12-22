<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

final readonly class InfoPageSectionResponse
{
    public function __construct(
        public string $heading,
        public string $body,
    ) {
    }
}
