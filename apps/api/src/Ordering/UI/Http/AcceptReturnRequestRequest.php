<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\StaffNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/return-requests/{requestId}/acceptance. All keys are required. The values are taken as
 * JSON gives them and validated, never cast; the note (required) follows the rules of StaffNote and `lines` (null for all the
 * pieces requested) has the shape of ReturnLinesInput. How many pieces of each line may be accepted is the rule of the
 * request (422 at `lines[i]`).
 */
#[OA\Schema(description: 'The acceptance of a request based on the version of the request the staff member saw: a return of the order with the pieces accepted.', required: ['version', 'note', 'lines'])]
final readonly class AcceptReturnRequestRequest
{
    public function __construct(
        #[OA\Property(type: 'integer', description: 'The `version` of the request the decision is based on.', minimum: 1, example: 1)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zgłoszenia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zgłoszenia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zgłoszenia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[OA\Property(type: 'string', description: 'The note of the return, required like the note of a return registered from the panel: one line with a visible character, at most 500 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators.', maxLength: StaffNote::MAX_LENGTH, example: 'Przyjęte po oględzinach')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Notatka jest wymagana.'),
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\NotBlank(message: 'Notatka jest wymagana.', normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
        #[OA\Property(
            description: 'The pieces accepted: null for all the pieces requested; otherwise each variant of the request at most once, 0 up to its pieces requested, a variant left out is 0, and at least one piece in all. At most 50 elements.',
            type: 'array',
            maxItems: Order::MAX_LINES,
            nullable: true,
            items: new OA\Items(
                required: ['variantId', 'quantity'],
                properties: [
                    new OA\Property(property: 'variantId', type: 'string', format: 'uuid', description: 'A variant of a line of the request (any letter case).'),
                    new OA\Property(property: 'quantity', type: 'integer', minimum: 0, maximum: OrderLine::MAX_QUANTITY, description: 'Pieces accepted, at most the pieces requested.'),
                ],
                type: 'object',
            ),
        )]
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
