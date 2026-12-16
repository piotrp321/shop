<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

use App\Payment\Application\Query\ListPaymentRefunds;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/payment-refunds. `state` is taken as it comes (`mixed`) and checked here, so a
 * value of the wrong kind (`state[]=…`) gets the same Polish message as a bad value. The violation messages never
 * contain the submitted value.
 */
final class PaymentRefundListQuery
{
    public const array STATES = ['pending', 'completed'];
    public const string BAD_STATE = 'Stan zwrotów może mieć tylko wartość pending albo completed.';
    /** Longer than any cursor the API hands out. */
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    public function __construct(
        // A string checked by validateState; `pending` when not given.
        #[OA\Property(type: 'string', enum: self::STATES, default: 'pending')]
        public readonly mixed $state = 'pending',
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListPaymentRefunds::MAX_PER_PAGE)]
    public int $perPage = ListPaymentRefunds::DEFAULT_PER_PAGE;

    #[Assert\Callback]
    public function validateState(ExecutionContextInterface $context): void
    {
        if (!\in_array($this->state, self::STATES, true)) {
            $context->buildViolation(self::BAD_STATE)->atPath('state')->addViolation();
        }
    }
}
