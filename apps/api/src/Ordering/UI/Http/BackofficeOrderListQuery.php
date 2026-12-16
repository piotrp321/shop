<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\InvalidBackofficeOrderList;
use App\Ordering\Application\Query\ListBackofficeOrders;
use App\Ordering\Application\Query\OrderPlacedRange;
use App\Ordering\Application\Query\OrderSearchTerm;
use App\Ordering\Domain\ControlCharacters;
use App\Ordering\Domain\OrderOwner;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/orders. The violation messages never contain the submitted value. `sort`, `refund`, `q`,
 * `placedFrom`, `placedTo` and `customerId` are taken as they come (`mixed`) and checked here, so a value of the wrong kind
 * (`q[]=…`) gets the same Polish message as a bad text, not the English one of the serializer.
 */
final class BackofficeOrderListQuery
{
    /** The values of OrderStatus. */
    public const array STATUSES = ['new', 'paid', 'shipped', 'delivered', 'cancelled', 'returned'];
    /** The values of BackofficeOrderSort that are keys of the `sort` parameter (the due date of the refunds is not one). */
    public const array SORTS = ['-placedAt', 'placedAt', '-total', 'total'];
    public const string BAD_SORT = 'Sortowanie może mieć tylko wartość -placedAt, placedAt, -total albo total.';
    /** The values of the `refund` parameter. */
    public const array REFUNDS = ['pending', 'overdue'];
    public const string BAD_REFUND = 'Filtr zwrotów może mieć tylko wartość pending albo overdue.';
    /** The values of PaymentState, the `payment` parameter. */
    public const array PAYMENTS = ['awaiting', 'unpaid', 'paid', 'refund_pending', 'partially_refunded', 'refunded'];
    public const string BAD_PAYMENT = 'Filtr płatności może mieć tylko wartość awaiting, unpaid, paid, refund_pending, partially_refunded albo refunded.';
    public const string BAD_DELIVERY_METHOD = 'Identyfikator metody dostawy jest nieprawidłowy.';
    public const string BAD_TERM = 'Szukana fraza to numer zamówienia albo tekst od 3 do 100 znaków bez znaków sterujących.';
    public const string BAD_DAY = 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.';
    public const string BAD_CUSTOMER = 'Identyfikator klienta ma od 1 do 255 znaków bez znaków sterujących.';
    public const string CUSTOMER_EXCLUDES = 'Zamówienia klienta łączą się tylko z filtrem statusu: bez wyszukiwania, sortowania, zakresu dat, zwrotów, płatności i metody dostawy.';
    /** Longer than any cursor the API hands out (a sort, a moment and a UUID in JSON and base64url). */
    public const int MAX_CURSOR_LENGTH = 2048;
    /** Also of the cursor of the orders of a customer (CustomerOrderListQuery). */
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';
    public const string BAD_STATUS = 'Status zamówienia jest nieprawidłowy.';

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: self::BAD_STATUS)]
        public readonly ?string $status = null,
        // A string checked by validateRefund.
        #[OA\Property(type: 'string', enum: self::REFUNDS, nullable: true)]
        public readonly mixed $refund = null,
        // A string checked by validateSearch: an order number, or 3 to 100 characters without a control character (a NUL
        // among them: the driver would cut the term there and search for something else).
        #[OA\Property(type: 'string', nullable: true, minLength: 3, maxLength: ListBackofficeOrders::MAX_QUERY_LENGTH)]
        public readonly mixed $q = null,
        // A string checked by validateSort.
        #[OA\Property(type: 'string', enum: self::SORTS, nullable: true)]
        public readonly mixed $sort = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
        // `YYYY-MM-DD`, a day of Europe/Warsaw, checked by validateRange.
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public readonly mixed $placedFrom = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public readonly mixed $placedTo = null,
        // A string checked by validateCustomer: the `sub` of an account of the store, 1 to 255 characters without a
        // control character.
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: OrderOwner::MAX_CUSTOMER_ID_LENGTH)]
        public readonly mixed $customerId = null,
        // A string checked by validatePayment.
        #[OA\Property(type: 'string', enum: self::PAYMENTS, nullable: true)]
        public readonly mixed $payment = null,
        #[Assert\NotBlank(allowNull: true, message: self::BAD_DELIVERY_METHOD)]
        #[Assert\Uuid(message: self::BAD_DELIVERY_METHOD)]
        public readonly ?string $deliveryMethodId = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListBackofficeOrders::MAX_PER_PAGE)]
    public int $perPage = ListBackofficeOrders::DEFAULT_PER_PAGE;

    /**
     * The sort is one of SORTS; a value of another kind (`sort[]=…`) is the same violation.
     */
    #[Assert\Callback]
    public function validateSort(ExecutionContextInterface $context): void
    {
        if (null !== $this->sort && !\in_array($this->sort, self::SORTS, true)) {
            $context->buildViolation(self::BAD_SORT)->atPath('sort')->addViolation();
        }
    }

    /**
     * The refund filter is one of REFUNDS; a value of another kind (`refund[]=…`) is the same violation.
     */
    #[Assert\Callback]
    public function validateRefund(ExecutionContextInterface $context): void
    {
        if (null !== $this->refund && !\in_array($this->refund, self::REFUNDS, true)) {
            $context->buildViolation(self::BAD_REFUND)->atPath('refund')->addViolation();
        }
    }

    /**
     * The payment filter is one of PAYMENTS; a value of another kind (`payment[]=…`) is the same violation. The pending
     * refunds are a payment state of their own (refund_pending), so the two filters do not combine.
     */
    #[Assert\Callback]
    public function validatePayment(ExecutionContextInterface $context): void
    {
        if (null === $this->payment) {
            return;
        }
        if (!\in_array($this->payment, self::PAYMENTS, true)) {
            $context->buildViolation(self::BAD_PAYMENT)->atPath('payment')->addViolation();
        } elseif (null !== $this->refund) {
            $context->buildViolation('Zwroty do wykonania nie łączą się z filtrem płatności.')->atPath('payment')->addViolation();
        }
    }

    /**
     * The search term is an order number or a fragment (OrderSearchTerm); the message does not repeat it.
     */
    #[Assert\Callback]
    public function validateSearch(ExecutionContextInterface $context): void
    {
        if (null === $this->q) {
            return;
        }
        try {
            if (!\is_string($this->q)) {
                throw InvalidBackofficeOrderList::searchTerm();
            }
            OrderSearchTerm::parse($this->q);
        } catch (InvalidBackofficeOrderList) {
            $context->buildViolation(self::BAD_TERM)->atPath('q')->addViolation();
        }
    }

    /**
     * Both days are dates, the first not after the last.
     */
    #[Assert\Callback]
    public function validateRange(ExecutionContextInterface $context): void
    {
        $valid = true;
        foreach (['placedFrom' => $this->placedFrom, 'placedTo' => $this->placedTo] as $path => $day) {
            if (null !== $day && !(\is_string($day) && null !== OrderPlacedRange::dayStart($day))) {
                $context->buildViolation(self::BAD_DAY)->atPath($path)->addViolation();
                $valid = false;
            }
        }
        if ($valid && \is_string($this->placedFrom) && \is_string($this->placedTo) && OrderPlacedRange::dayStart($this->placedFrom) > OrderPlacedRange::dayStart($this->placedTo)) {
            $context->buildViolation('Data „Do” nie może być wcześniejsza niż data „Od”.')->atPath('placedTo')->addViolation();
        }
    }

    /**
     * The customer is the `sub` of an account; its orders are read on their partial index newest first, so they take
     * the status filter only: the violation is on each of the other filters given.
     */
    #[Assert\Callback]
    public function validateCustomer(ExecutionContextInterface $context): void
    {
        if (null === $this->customerId) {
            return;
        }
        if (!\is_string($this->customerId) || '' === $this->customerId || mb_strlen($this->customerId) > OrderOwner::MAX_CUSTOMER_ID_LENGTH || ControlCharacters::in($this->customerId)) {
            $context->buildViolation(self::BAD_CUSTOMER)->atPath('customerId')->addViolation();
        }
        foreach (['q' => $this->q, 'sort' => $this->sort, 'placedFrom' => $this->placedFrom, 'placedTo' => $this->placedTo, 'refund' => $this->refund, 'payment' => $this->payment, 'deliveryMethodId' => $this->deliveryMethodId] as $path => $value) {
            if (null !== $value) {
                $context->buildViolation(self::CUSTOMER_EXCLUDES)->atPath($path)->addViolation();
            }
        }
    }

    /**
     * The combinations that no index serves, or that have no meaning: the pending refunds have their own order and no
     * range of days, and the amount takes no search term, no range of days and no delivery method. The violation is on the field to change:
     * `sort` for the amount, `sort` for the pending refunds with a sort, the days for the pending refunds with them.
     */
    #[Assert\Callback]
    public function validateSortWithFilters(ExecutionContextInterface $context): void
    {
        $hasRange = null !== $this->placedFrom || null !== $this->placedTo;
        if (null !== $this->refund && $hasRange) {
            foreach (['placedFrom' => $this->placedFrom, 'placedTo' => $this->placedTo] as $path => $day) {
                if (null !== $day) {
                    $context->buildViolation('Zwroty do wykonania nie łączą się z zakresem dat.')->atPath($path)->addViolation();
                }
            }
        }
        if (null === $this->sort || !\in_array($this->sort, self::SORTS, true)) {
            return;
        }
        if (null !== $this->refund) {
            $context->buildViolation('Zwroty do wykonania mają własną kolejność, więc nie przyjmują sortowania.')->atPath('sort')->addViolation();
        } elseif (\in_array($this->sort, ['-total', 'total'], true) && (null !== $this->q || $hasRange || null !== $this->deliveryMethodId)) {
            $context->buildViolation('Sortowania po kwocie nie da się połączyć z zakresem dat, wyszukiwaniem ani metodą dostawy.')->atPath('sort')->addViolation();
        }
    }
}
