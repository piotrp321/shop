<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\Order;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of POST /api/v1/admin/orders/{orderId}/return-quote. The key is required, null for the whole order; the list
 * has the shape of ReturnLinesInput, like the one of a return.
 */
final readonly class ReturnQuoteRequest
{
    public function __construct(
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
