<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\OrderNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/notes. The key is required. The text is taken as JSON gives it and
 * validated, never cast; the rules are the ones of OrderNote, with its messages, so a staff member sees them at the
 * field. The staff member is never part of the body, it comes from the token.
 */
final readonly class AddOrderNoteRequest
{
    public function __construct(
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
