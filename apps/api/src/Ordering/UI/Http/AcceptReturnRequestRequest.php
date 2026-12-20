<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\StaffNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/return-requests/{requestId}/acceptance. All keys are required. The values are taken as
 * JSON gives them and validated, never cast; the note (required) follows the rules of StaffNote and `lines` (null for all the
 * pieces requested) has the shape of ReturnLinesInput. How many pieces of each line may be accepted is the rule of the
 * request (422 at `lines[i]`).
 */
final readonly class AcceptReturnRequestRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zgłoszenia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zgłoszenia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zgłoszenia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Notatka jest wymagana.'),
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\NotBlank(message: 'Notatka jest wymagana.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
        public mixed $lines,
    ) {
    }

    #[Assert\Callback]
    public function validateLines(ExecutionContextInterface $context): void
    {
        $violation = null === $this->lines ? null : ReturnLinesInput::violation($this->lines);
        if (null !== $violation) {
            $context->buildViolation($violation[1])->atPath($violation[0])->addViolation();
        }
    }

    /**
     * @return list<ReturnLine>|null the lines once validated, null for all the pieces requested
     */
    public function lines(): ?array
    {
        return null === $this->lines ? null : ReturnLinesInput::lines($this->lines);
    }
}
