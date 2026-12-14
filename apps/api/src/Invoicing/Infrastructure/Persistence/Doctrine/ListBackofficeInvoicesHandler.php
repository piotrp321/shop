<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine;

use App\Invoicing\Application\Port\OrderIds;
use App\Invoicing\Application\Query\BackofficeInvoiceCursor;
use App\Invoicing\Application\Query\BackofficeInvoiceListItem;
use App\Invoicing\Application\Query\BackofficeInvoicePage;
use App\Invoicing\Application\Query\InvalidBackofficeInvoiceCursor;
use App\Invoicing\Application\Query\InvoiceSearchTerm;
use App\Invoicing\Application\Query\ListBackofficeInvoices;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\KsefStatus;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The invoice list of the panel read with DBAL by a keyset (docs/features/invoicing/spec.md, F14, "Indeksy"). Each
 * page reads an index in its order: a document number its unique index, an order the index of the order, a NIP
 * invoicing_invoice_buyer_nip_issued_at_id_idx, a customer invoicing_invoice_customer_issued_at_id_idx, the kind and
 * the state in KSeF their indexes in the order of the issue,
 * the dates and no filter (issued_at, id), the sort by the total (total_gross, id). The total (BoundedCounter, the same
 * conditions) only on a first page that has a next one.
 *
 * The page takes the ids and keys from the index alone and only then reads its rows by the primary key (a nested loop
 * keeps the order). With the whole row the planner weighs the reads of the table too, and the index of the dates, in the
 * order of the table, wins over the index of the filter: the state in KSeF follows the date (from the day KSeF was
 * turned on every document is accepted), so the newest page of `off` walked millions of accepted rows (2.4 s on 9.8
 * million documents, 0.4 ms read this way).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListBackofficeInvoicesHandler
{
    private const string COLUMNS = "i.id, i.kind, i.correction_kind, i.number, i.order_id, i.order_number, i.issued_at, i.total_gross, i.buyer->>'name' AS buyer_name, i.buyer_nip, i.personal_data_removed, i.ksef_status";

    public function __construct(
        private Connection $connection,
        private BoundedCounter $counter,
        private OrderIds $orderIds,
    ) {
    }

    /**
     * @throws InvalidBackofficeInvoiceCursor
     */
    public function __invoke(ListBackofficeInvoices $query): BackofficeInvoicePage
    {
        $sort = $query->sort;
        $after = null === $query->after ? null : BackofficeInvoiceCursor::decode($query->after, $sort);
        [$conditions, $parameters] = $this->conditions($query);
        if (null === $conditions) {
            // An order number of no order: no document.
            return new BackofficeInvoicePage([], null, null === $after ? new BoundedCount(0, false) : null);
        }
        $key = $sort->byTotal() ? 'total_gross' : 'issued_at';
        $direction = $sort->isDescending() ? 'DESC' : 'ASC';
        $page = $conditions;
        $pageParameters = $parameters;
        if (null !== $after) {
            $page[] = \sprintf('(%s, id) %s (:afterValue, CAST(:afterId AS uuid))', $key, $sort->isDescending() ? '<' : '>');
            $pageParameters['afterValue'] = $after->value instanceof \DateTimeImmutable ? $after->value->format('Y-m-d H:i:s.uP') : $after->value;
            $pageParameters['afterId'] = $after->id;
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT %1$s FROM (SELECT id, %3$s FROM invoicing_invoice%2$s ORDER BY %3$s %4$s, id %4$s LIMIT %5$d) page'
                .' JOIN invoicing_invoice i ON i.id = page.id ORDER BY page.%3$s %4$s, page.id %4$s',
                self::COLUMNS,
                [] === $page ? '' : ' WHERE '.implode(' AND ', $page),
                $key,
                $direction,
                $query->perPage + 1,
            ),
            $pageParameters,
        );
        $hasNext = \count($rows) > $query->perPage;
        $items = array_map(self::item(...), \array_slice($rows, 0, $query->perPage));

        $next = null;
        if ($hasNext) {
            $last = end($items);
            \assert($last instanceof BackofficeInvoiceListItem);
            $next = BackofficeInvoiceCursor::after($last, $sort)->encode();
        }
        $total = null;
        if (null === $after) {
            $total = $hasNext ? $this->counter->count('invoicing_invoice', $conditions, $parameters) : new BoundedCount(\count($items), false);
        }

        return new BackofficeInvoicePage($items, $next, $total);
    }

    /**
     * @return array{list<string>|null, array<string, mixed>} the conditions of the list without the cursor and their
     *                                                        values; null conditions for an order number of no order
     */
    private function conditions(ListBackofficeInvoices $query): array
    {
        $conditions = [];
        $parameters = [];
        $search = $query->search;
        if (null !== $search) {
            if (InvoiceSearchTerm::ORDER === $search->field) {
                $orderId = $this->orderIds->idOf($search->value);
                if (null === $orderId) {
                    return [null, []];
                }
                $conditions[] = 'order_id = :orderId';
                $parameters['orderId'] = $orderId;
            } elseif (InvoiceSearchTerm::DOCUMENT === $search->field) {
                $conditions[] = 'number = :number';
                $parameters['number'] = $search->value;
            } else {
                $conditions[] = 'buyer_nip = :nip';
                $parameters['nip'] = $search->value;
            }
        }
        if (null !== $query->customerId) {
            $conditions[] = 'customer_id = :customerId';
            $parameters['customerId'] = $query->customerId;
        }
        if (null !== $query->kind) {
            $conditions[] = 'kind = :kind';
            $parameters['kind'] = $query->kind->value;
        }
        if (null !== $query->ksefStatus) {
            $conditions[] = 'ksef_status = :ksefStatus';
            $parameters['ksefStatus'] = $query->ksefStatus->value;
        }
        if (null !== $query->issuedFrom) {
            $conditions[] = 'issued_at >= :issuedFrom';
            $parameters['issuedFrom'] = $query->issuedFrom->format('Y-m-d H:i:s.uP');
        }
        if (null !== $query->issuedBefore) {
            $conditions[] = 'issued_at < :issuedBefore';
            $parameters['issuedBefore'] = $query->issuedBefore->format('Y-m-d H:i:s.uP');
        }

        return [$conditions, $parameters];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function item(array $row): BackofficeInvoiceListItem
    {
        $text = static function (string $column) use ($row): string {
            $value = $row[$column];
            \assert(\is_string($value));

            return $value;
        };
        $correctionKind = $row['correction_kind'];
        \assert(null === $correctionKind || \is_string($correctionKind));
        $nip = $row['buyer_nip'];
        \assert(null === $nip || \is_string($nip));
        $total = $row['total_gross'];
        \assert(\is_int($total));
        $removed = $row['personal_data_removed'];
        \assert(\is_bool($removed));
        $buyerName = $row['buyer_name'];
        \assert(null === $buyerName || \is_string($buyerName));

        return new BackofficeInvoiceListItem(
            $text('id'),
            InvoiceKind::from($text('kind')),
            null === $correctionKind ? null : CorrectionKind::from($correctionKind),
            $text('number'),
            $text('order_id'),
            $text('order_number'),
            new \DateTimeImmutable($text('issued_at')),
            $total,
            $buyerName ?? '',
            $nip,
            $removed,
            KsefStatus::from($text('ksef_status')),
        );
    }
}
