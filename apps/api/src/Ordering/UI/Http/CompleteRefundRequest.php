<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\StaffNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/refund-completion. All keys are required. The values are taken as JSON
 * gives them and validated, never cast; the note follows the rules of StaffNote, with its messages. The staff member
 * is never part of the body, it comes from the token.
 */
#[OA\Schema(description: 'A refund of an order marked made, based on the version of the order the staff member saw.', required: ['returnId', 'version', 'note'])]
final readonly class CompleteRefundRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'The return whose refund was made (`returns[].returnId` of the order, UUID); null for the refund of the cancellation (`refund` of the order).', format: 'uuid', nullable: true, example: '0193a000-0000-7000-8000-000000000002')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Wskaż zwrot.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wskaż zwrot.'),
        ])]
        public mixed $returnId,
        #[OA\Property(type: 'integer', description: 'The `version` of the order the completion is based on.', minimum: 1, example: 3)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[OA\Property(type: 'string', description: 'One line, at most 500 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators; null or a text without a visible character for none.', maxLength: StaffNote::MAX_LENGTH, nullable: true, example: 'Przelew wysłany')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
    ) {
    }
}
