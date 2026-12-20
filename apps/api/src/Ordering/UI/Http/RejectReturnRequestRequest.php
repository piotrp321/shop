<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Domain\StaffNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/v1/admin/return-requests/{requestId}/rejection. All keys are required; the reason follows the
 * rules of ReturnRequest::reject() (a note of staff, required), checked here with its messages.
 */
final readonly class RejectReturnRequestRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zgłoszenia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zgłoszenia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zgłoszenia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Podaj powód odrzucenia.'),
            new Assert\Type('string', message: 'Powód odrzucenia musi być tekstem.'),
            new TextCharacters(message: 'Powód odrzucenia zawiera niedozwolone znaki.'),
            new Assert\NotBlank(message: 'Podaj powód odrzucenia.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Powód odrzucenia może mieć najwyżej 500 znaków.', charsetMessage: 'Powód odrzucenia zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $reason,
    ) {
    }
}
