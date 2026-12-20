<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/products/{id}/publish and /unpublish. The version is taken as JSON gives it, never cast.
 */
final readonly class PublicationRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Podaj wersję produktu.'),
            new Assert\Type('integer', message: 'Podaj wersję produktu.'),
            new Assert\Positive(message: 'Podaj wersję produktu.'),
        ])]
        public mixed $version = null,
    ) {
    }
}
