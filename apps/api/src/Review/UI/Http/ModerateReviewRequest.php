<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/reviews/{reviewId}/approval and /rejection. All keys are required.
 */
final readonly class ModerateReviewRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja opinii jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja opinii musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja opinii musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $expectedVersion,
    ) {
    }
}
