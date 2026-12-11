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
 * Body of POST /api/v1/admin/orders/{orderId}/return-restock. All keys are required. The values are taken as JSON
 * gives them and validated, never cast; the note follows the rules of StaffNote and `lines` has the shape of
 * ReturnLinesInput. Which variants belong to the order and how many pieces it has is for the domain (422 without a
 * field). The staff member is never part of the body, it comes from the token.
 */
#[OA\Schema(description: 'The pieces of a return of an order fit for sale, put back on the stock, based on the version of the order the staff member saw.', required: ['returnId', 'version', 'warehouseId', 'note', 'lines'])]
final readonly class RestockReturnRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'The return of the order whose goods come back (`returns[].returnId` of the order, UUID).', format: 'uuid', example: '0193a000-0000-7000-8000-000000000002')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wskaż zwrot.'),
            new Assert\Type('string', message: 'Wskaż zwrot.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wskaż zwrot.'),
        ])]
        public mixed $returnId,
        #[OA\Property(type: 'integer', description: 'The `version` of the order the restock is based on.', minimum: 1, example: 4)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wersja zamówienia jest wymagana.'),
            new Assert\Type('integer', message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
            new Assert\Positive(message: 'Wersja zamówienia musi być liczbą całkowitą od 1.'),
        ])]
        public mixed $version,
        #[OA\Property(type: 'string', description: 'The warehouse the pieces come back into (UUID).', format: 'uuid', example: '0193a000-0000-7000-8000-000000000001')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: 'Wybierz magazyn.'),
            new Assert\Type('string', message: 'Wybierz magazyn.'),
            new Assert\Regex(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', message: 'Wybierz magazyn.'),
        ])]
        public mixed $warehouseId,
        #[OA\Property(type: 'string', description: 'One line, at most 500 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators; null or a text without a visible character for none.', maxLength: StaffNote::MAX_LENGTH, nullable: true, example: 'Jedna para zniszczona')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: 'Notatka musi być tekstem.'),
            new TextCharacters(message: 'Notatka zawiera niedozwolone znaki.'),
            new Assert\Length(max: StaffNote::MAX_LENGTH, maxMessage: 'Notatka może mieć najwyżej 500 znaków.', charsetMessage: 'Notatka zawiera niedozwolone znaki.', normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $note,
        #[OA\Property(
            description: 'The pieces fit for sale of the lines of the return: each variant of the order at most once, 0 up to the pieces of its line returned with the return; a line left out is 0. An empty list records that nothing is fit for sale. At most 50 elements.',
            type: 'array',
            maxItems: Order::MAX_LINES,
            items: new OA\Items(
                required: ['variantId', 'quantity'],
                properties: [
                    new OA\Property(property: 'variantId', type: 'string', format: 'uuid', description: 'A variant of a line of the order (any letter case).'),
                    new OA\Property(property: 'quantity', type: 'integer', minimum: 0, maximum: OrderLine::MAX_QUANTITY, description: 'Pieces fit for sale, at most the pieces of the line returned with the return.'),
                ],
                type: 'object',
            ),
        )]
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
