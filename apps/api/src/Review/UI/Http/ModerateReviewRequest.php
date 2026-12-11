<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/reviews/{reviewId}/approval and /rejection. All keys are required.
 */
#[OA\Schema(description: 'A decision on a review based on the version the staff member saw.', required: ['expectedVersion'])]
final readonly class ModerateReviewRequest
{
    public function __construct(
        #[OA\Property(type: 'integer', description: 'The `version` of the review the decision is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja opinii jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja opinii musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja opinii musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $expectedVersion,
    ) {
    }
}
