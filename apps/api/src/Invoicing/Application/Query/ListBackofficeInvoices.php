<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\KsefStatus;

/**
 * A page of the invoice list of the panel (docs/features/invoicing/spec.md, F14). The search narrows the list to a few
 * documents, so it goes with every filter and sort; without it the filters of kind, of KSeF and of dates go with the
 * sorts by date only (isSupported()), so each page reads an index in its order. $issuedFrom and $issuedBefore are the
 * instants [from, before) of the days of the filter. $after is the nextCursor of the previous page of the same sort.
 */
final readonly class ListBackofficeInvoices
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    public function __construct(
        public ?InvoiceSearchTerm $search = null,
        public ?InvoiceKind $kind = null,
        public ?KsefStatus $ksefStatus = null,
        public ?\DateTimeImmutable $issuedFrom = null,
        public ?\DateTimeImmutable $issuedBefore = null,
        public BackofficeInvoiceSort $sort = BackofficeInvoiceSort::IssuedDescending,
        public ?string $after = null,
        public int $perPage = self::DEFAULT_PER_PAGE,
    ) {
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new \InvalidArgumentException(\sprintf('A page has 1 to %d documents.', self::MAX_PER_PAGE));
        }
        if (!self::isSupported($search, null !== $kind || null !== $ksefStatus || null !== $issuedFrom || null !== $issuedBefore, $sort)) {
            throw new \InvalidArgumentException('The sort by the total goes with the filters only in a search.');
        }
    }

    public static function isSupported(?InvoiceSearchTerm $search, bool $filtered, BackofficeInvoiceSort $sort): bool
    {
        return null !== $search || !$filtered || !$sort->byTotal();
    }
}
