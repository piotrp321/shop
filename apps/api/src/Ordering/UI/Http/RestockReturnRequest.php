<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\StaffNote;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/return-restock. All keys are required. The values are taken as JSON
 * gives them and validated, never cast; the note follows the rules of StaffNote and `lines` has the shape of
 * ReturnLinesInput. Which variants belong to the order and how many pieces it has is for the domain (422 without a
 * field). The staff member is never part of the body, it comes from the token.
 */
final readonly class RestockReturnRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wskaż zwrot.'),
            new Assert\Type('string', message: 'Wskaż zwrot.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wskaż zwrot.'),
        ])]
        public mixed $returnId,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz magazyn.'),
            new Assert\Type('string', message: 'Wybierz magazyn.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wybierz magazyn.'),
        ])]
        public mixed $warehouseId,
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
        #[Assert\NotNull(message: 'Lista pozycji jest wymagana.')]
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
     * @return list<ReturnLine> the lines once validated
     */
    public function lines(): array
    {
        return ReturnLinesInput::lines($this->lines);
    }
}
