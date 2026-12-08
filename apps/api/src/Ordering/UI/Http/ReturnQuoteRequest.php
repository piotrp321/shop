<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderLine;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/return-quote. The key is required, null for the whole order; the list
 * has the shape of ReturnLinesInput, like the one of a return.
 */
#[OA\Schema(description: 'The pieces of an order a return would take back.', required: ['lines'])]
final readonly class ReturnQuoteRequest
{
    public function __construct(
        #[OA\Property(
            description: 'The returned pieces as a return takes them: each variant of the order at most once, 0 up to the quantity of its line, at least one piece in all; a line left out is 0. Null for the whole order. At most 50 elements.',
            type: 'array',
            maxItems: Order::MAX_LINES,
            nullable: true,
            items: new OA\Items(
                required: ['variantId', 'quantity'],
                properties: [
                    new OA\Property(property: 'variantId', type: 'string', format: 'uuid', description: 'A variant of a line of the order (any letter case).'),
                    new OA\Property(property: 'quantity', type: 'integer', minimum: 0, maximum: OrderLine::MAX_QUANTITY, description: 'Returned pieces, at most the quantity of the line.'),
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
     * @return list<ReturnLine>|null the returned pieces once validated, null for the whole order
     */
    public function lines(): ?array
    {
        return null === $this->lines ? null : ReturnLinesInput::lines($this->lines);
    }
}
