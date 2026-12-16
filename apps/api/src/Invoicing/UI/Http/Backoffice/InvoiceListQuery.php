<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Invoicing\Application\Query\BackofficeInvoiceSort;
use App\Invoicing\Application\Query\InvoiceSearchTerm;
use App\Invoicing\Application\Query\ListBackofficeInvoices;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\KsefStatus;
use App\Shared\Domain\Text;
use App\Shared\Domain\WarsawDay;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/invoices (docs/features/invoicing/spec.md, F14). Every parameter but the page is
 * taken as it comes (`mixed`) and checked here, so a value of the wrong kind (`q[]=…`) gets the same Polish message as
 * a bad text. The violation messages never contain the submitted value.
 */
final class InvoiceListQuery
{
    public const array KINDS = ['invoice', 'correction'];
    public const string BAD_KIND = 'Typ dokumentu może mieć tylko wartość invoice albo correction.';
    public const array KSEF_STATUSES = ['off', 'queued', 'waiting', 'pending', 'accepted', 'rejected'];
    public const string BAD_KSEF_STATUS = 'Status KSeF może mieć tylko wartość off, queued, waiting, pending, accepted albo rejected.';
    public const array SORTS = ['-issuedAt', 'issuedAt', '-total', 'total'];
    public const string BAD_SORT = 'Sortowanie może mieć tylko wartość -issuedAt, issuedAt, -total albo total.';
    public const string SORT_EXCLUDES = 'Sortowanie po kwocie łączy się z filtrami typu, statusu KSeF, dat i klienta tylko przy wyszukiwaniu.';
    public const string BAD_TERM = 'Szukaj po pełnym numerze dokumentu (FV/1/12/2026), numerze zamówienia (R-100001) albo NIP (10 cyfr).';
    public const string BAD_DAY = 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.';
    public const string INVERTED_RANGE = 'Data „Do” nie może być wcześniejsza niż data „Od”.';
    /** Longer than any cursor the API hands out (a sort, a moment and a UUID in JSON and base64url). */
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';
    public const string BAD_CUSTOMER = 'Identyfikator klienta ma od 1 do 255 znaków bez znaków sterujących.';
    /** The length of invoicing_invoice.customer_id, the `sub` of an account of the shop. */
    public const int MAX_CUSTOMER_ID_LENGTH = 255;

    public function __construct(
        // A string checked by validateSearch.
        #[OA\Property(type: 'string', nullable: true, maxLength: InvoiceSearchTerm::MAX_LENGTH)]
        public readonly mixed $q = null,
        #[OA\Property(type: 'string', enum: self::KINDS, nullable: true)]
        public readonly mixed $kind = null,
        #[OA\Property(type: 'string', enum: self::KSEF_STATUSES, nullable: true)]
        public readonly mixed $ksefStatus = null,
        // `YYYY-MM-DD`, days of Europe/Warsaw, checked by validateRange.
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public readonly mixed $issuedFrom = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public readonly mixed $issuedTo = null,
        #[OA\Property(type: 'string', enum: self::SORTS, nullable: true)]
        public readonly mixed $sort = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
        // A string checked by validateCustomer: the `sub` of an account, 1 to 255 characters without a control
        // character.
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: self::MAX_CUSTOMER_ID_LENGTH)]
        public readonly mixed $customerId = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListBackofficeInvoices::MAX_PER_PAGE)]
    public int $perPage = ListBackofficeInvoices::DEFAULT_PER_PAGE;

    #[Assert\Callback]
    public function validateSearch(ExecutionContextInterface $context): void
    {
        if (null !== $this->q && null === $this->search()) {
            $context->buildViolation(self::BAD_TERM)->atPath('q')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateFilters(ExecutionContextInterface $context): void
    {
        if (null !== $this->kind && !\in_array($this->kind, self::KINDS, true)) {
            $context->buildViolation(self::BAD_KIND)->atPath('kind')->addViolation();
        }
        if (null !== $this->ksefStatus && !\in_array($this->ksefStatus, self::KSEF_STATUSES, true)) {
            $context->buildViolation(self::BAD_KSEF_STATUS)->atPath('ksefStatus')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateCustomer(ExecutionContextInterface $context): void
    {
        if (null !== $this->customerId && null === $this->customer()) {
            $context->buildViolation(self::BAD_CUSTOMER)->atPath('customerId')->addViolation();
        }
    }

    /**
     * Both days are dates, the first not after the last.
     */
    #[Assert\Callback]
    public function validateRange(ExecutionContextInterface $context): void
    {
        $valid = true;
        foreach (['issuedFrom' => $this->issuedFrom, 'issuedTo' => $this->issuedTo] as $path => $day) {
            if (null !== $day && null === self::dayStart($day)) {
                $context->buildViolation(self::BAD_DAY)->atPath($path)->addViolation();
                $valid = false;
            }
        }
        if ($valid && null !== $this->issuedFrom && null !== $this->issuedTo && self::dayStart($this->issuedFrom) > self::dayStart($this->issuedTo)) {
            $context->buildViolation(self::INVERTED_RANGE)->atPath('issuedTo')->addViolation();
        }
    }

    /**
     * The sort is one of SORTS, and the sort by the total goes with the other filters only in a search.
     */
    #[Assert\Callback]
    public function validateSort(ExecutionContextInterface $context): void
    {
        if (null === $this->sort) {
            return;
        }
        if (!\in_array($this->sort, self::SORTS, true)) {
            $context->buildViolation(self::BAD_SORT)->atPath('sort')->addViolation();

            return;
        }
        $filtered = null !== $this->kind || null !== $this->ksefStatus || null !== $this->issuedFrom || null !== $this->issuedTo || null !== $this->customerId;
        if (!ListBackofficeInvoices::isSupported(null === $this->q ? null : $this->search(), $filtered, BackofficeInvoiceSort::from($this->sort))
            // A bad term has its own violation.
            && (null === $this->q || null !== $this->search())) {
            $context->buildViolation(self::SORT_EXCLUDES)->atPath('sort')->addViolation();
        }
    }

    /**
     * The query of a valid query string.
     */
    public function toQuery(): ListBackofficeInvoices
    {
        $from = null === $this->issuedFrom ? null : self::dayStart($this->issuedFrom);
        $to = null === $this->issuedTo ? null : self::dayStart($this->issuedTo);

        return new ListBackofficeInvoices(
            null === $this->q ? null : ($this->search() ?? throw new \LogicException('The term was validated.')),
            match ($this->kind) {
                'invoice' => InvoiceKind::Vat,
                'correction' => InvoiceKind::Correction,
                default => null,
            },
            \is_string($this->ksefStatus) ? KsefStatus::from($this->ksefStatus) : null,
            $from?->setTimezone(new \DateTimeZone('UTC')),
            $to?->modify('+1 day')->setTimezone(new \DateTimeZone('UTC')),
            \is_string($this->sort) ? BackofficeInvoiceSort::from($this->sort) : BackofficeInvoiceSort::IssuedDescending,
            $this->after,
            $this->perPage,
            $this->customer(),
        );
    }

    private function customer(): ?string
    {
        $id = $this->customerId;

        return \is_string($id) && '' !== $id && mb_strlen($id) <= self::MAX_CUSTOMER_ID_LENGTH && !Text::hasForbiddenCharacters($id) ? $id : null;
    }

    private function search(): ?InvoiceSearchTerm
    {
        return \is_string($this->q) ? InvoiceSearchTerm::parse($this->q) : null;
    }

    private static function dayStart(mixed $day): ?\DateTimeImmutable
    {
        return \is_string($day) ? WarsawDay::start($day) : null;
    }
}
