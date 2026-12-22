<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Domain\ProductReview;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/v1/me/reviews/{productId}. The values are taken as JSON gives them and validated, never cast; the
 * rules of ProductReview with its messages, each at its field.
 */
final class WriteReviewRequest
{
    private const string RATING = 'Wybierz ocenę od 1 do 5 gwiazdek.';
    private const string BODY_CHARACTERS = 'Treść opinii zawiera niedozwolone znaki.';

    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::RATING),
            new Assert\Type('integer', message: self::RATING),
            new Assert\Range(notInRangeMessage: self::RATING, min: 1, max: 5),
        ])]
        public mixed $rating = null,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Treść opinii musi być tekstem.'),
            new TextCharacters(message: self::BODY_CHARACTERS, allowed: ProductReview::BODY_ALLOWED),
            new Assert\Length(max: ProductReview::BODY_MAX_LENGTH, maxMessage: 'Treść opinii może mieć najwyżej 2000 znaków.', charsetMessage: self::BODY_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $body = null,
    ) {
    }
}
