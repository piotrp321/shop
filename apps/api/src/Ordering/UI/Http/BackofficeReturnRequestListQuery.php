<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\ListBackofficeReturnRequests;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Domain\ControlCharacters;
use App\Ordering\Domain\OrderOwner;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/return-requests. The violation messages never contain the submitted value.
 */
final class BackofficeReturnRequestListQuery
{
    /** The values of ReturnRequestStatus. */
    public const array STATUSES = ['submitted', 'accepted', 'rejected'];
    /** The values of ReturnRequestKind. */
    public const array KINDS = ['withdrawal', 'complaint'];
    public const string BAD_TERM = 'Wpisz numer zgłoszenia (R-100001/1) albo zamówienia (R-100001).';

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: 'Status zgłoszenia jest nieprawidłowy.')]
        public readonly ?string $status = null,
        #[Assert\Choice(choices: self::KINDS, message: 'Rodzaj zgłoszenia jest nieprawidłowy.')]
        public readonly ?string $kind = null,
        #[Assert\Length(min: 1, max: BackofficeOrderListQuery::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
        // A string checked by validateSearch: the number of an order or of a request (ReturnRequestSearch).
        #[OA\Property(type: 'string', nullable: true, maxLength: ReturnRequestSearch::MAX_LENGTH)]
        public readonly mixed $q = null,
        // A string checked by validateCustomer: the `sub` of an account.
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: OrderOwner::MAX_CUSTOMER_ID_LENGTH)]
        public readonly mixed $customerId = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListBackofficeReturnRequests::MAX_PER_PAGE)]
    public int $perPage = ListBackofficeReturnRequests::DEFAULT_PER_PAGE;

    /**
     * The account of these filters; null without one. Call after the validation.
     */
    public function customer(): ?string
    {
        return \is_string($this->customerId) ? $this->customerId : null;
    }

    /**
     * The customer is the `sub` of an account, as in the order list (BackofficeOrderListQuery::BAD_CUSTOMER).
     */
    #[Assert\Callback]
    public function validateCustomer(ExecutionContextInterface $context): void
    {
        if (null === $this->customerId) {
            return;
        }
        if (!\is_string($this->customerId) || '' === $this->customerId || mb_strlen($this->customerId) > OrderOwner::MAX_CUSTOMER_ID_LENGTH || ControlCharacters::in($this->customerId)) {
            $context->buildViolation(BackofficeOrderListQuery::BAD_CUSTOMER)->atPath('customerId')->addViolation();
        }
    }

    /**
     * The search for these filters; null without one. Call after the validation.
     */
    public function search(): ?ReturnRequestSearch
    {
        return \is_string($this->q) ? ReturnRequestSearch::parse($this->q) : null;
    }

    /**
     * The term is the number of an order or of a request; the message does not repeat it.
     */
    #[Assert\Callback]
    public function validateSearch(ExecutionContextInterface $context): void
    {
        if (null === $this->q) {
            return;
        }
        try {
            if (!\is_string($this->q)) {
                throw new \InvalidArgumentException('Not a text.');
            }
            ReturnRequestSearch::parse($this->q);
        } catch (\InvalidArgumentException) {
            $context->buildViolation(self::BAD_TERM)->atPath('q')->addViolation();
        }
    }
}
