<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\OrderNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/notes. The key is required. The text is taken as JSON gives it and
 * validated, never cast; the rules are the ones of OrderNote, with its messages, so a staff member sees them at the
 * field. The staff member is never part of the body, it comes from the token.
 */
#[OA\Schema(description: 'An internal note on an order, seen only by staff.', required: ['text'])]
final readonly class AddOrderNoteRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'The note: 1 to 2000 characters once trimmed of white space and invisible characters at the ends, several lines allowed (tab, LF, CR), without other control characters or line separators.', maxLength: OrderNote::MAX_LENGTH, example: "Klient dzwonił.\nProsi o dostawę po 16.")]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Notatka jest wymagana.'),
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.', allowed: OrderNote::ALLOWED),
            new Assert\NotBlank(message: 'Notatka jest wymagana.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: OrderNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 2000 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $text,
    ) {
    }
}
