<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

use App\Payment\Domain\RefundNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/payment-refunds/{paymentId}/completion. The key is required; the value is taken as JSON
 * gives it and validated, never cast; the note follows the rules of RefundNote. The staff member is never part of the
 * body, it comes from the token.
 */
#[OA\Schema(description: 'The refund of a payment done outside the shop, with an optional note.', required: ['note'])]
final readonly class CompletePaymentRefundRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'One line, at most 500 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators; null or a text without a visible character for none.', maxLength: RefundNote::MAX_LENGTH, nullable: true, example: 'Przelew zwrotny 2026-11-06')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\Length(max: RefundNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
    ) {
    }
}
