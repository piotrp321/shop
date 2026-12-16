<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A section of an information page.', required: ['heading', 'body'])]
final readonly class InfoPageSectionResponse
{
    public function __construct(
        #[OA\Property(example: 'Czas dostawy')]
        public string $heading,
        #[OA\Property(description: 'Plain text; a blank line separates the paragraphs.')]
        public string $body,
    ) {
    }
}
