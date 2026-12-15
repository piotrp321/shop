<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Copy\Sql;
use App\DemoData\Orders\InvoicesLoader;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * The document checks of demo-data:verify (step 9, spec "Spójność"; docs/features/invoicing/spec.md, D14): every order of
 * the generator shipped by the anchor has one invoice of its total, every one returned by the anchor one correction of
 * its return that takes the refund back, and every series of numbers runs from 1 without a gap or a repeat, with the
 * numbers of their series and sequences. An order shipped or returned after the anchor (by staff in the open shop) gets
 * its documents from Invoicing on the queue and is not checked here, nor is a document issued after the anchor (a new
 * invoice after a correction to zero); its documents are in the series check like any. Not part of `--scoped`.
 * Returns the violations; none means the documents are consistent.
 */
final readonly class InvoicesVerifier
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<string>
     */
    public function violations(RunContext $context): array
    {
        $parameters = [
            'orders' => $context->profile->orders,
            'anchor' => $context->anchor->format(\DateTimeInterface::ATOM),
            'ksef_from' => (new \DateTimeImmutable(InvoicesLoader::KSEF_FROM, new \DateTimeZone('Europe/Warsaw')))->format(\DateTimeInterface::ATOM),
        ];

        return [
            ...$this->listed('A shipped order of the generator has no single invoice of its total (orders)',
                "SELECT o.number, count(*) OVER () FROM ordering_order o
                 LEFT JOIN (SELECT order_id, count(*) AS invoices, min(total_gross) AS gross FROM invoicing_invoice WHERE kind = 'VAT' AND issued_at <= CAST(:anchor AS timestamptz) GROUP BY order_id) i ON i.order_id = o.id
                 WHERE ".Sql::GENERATED_ORDER.' AND o.shipped_at <= CAST(:anchor AS timestamptz)
                   AND (i.invoices IS DISTINCT FROM 1 OR i.gross <> o.total_gross)
                 ORDER BY o.number', $parameters),
            // One correction per return, in the order of the returns, of the refund of its return.
            ...$this->listed('A returned order of the generator has no correction of its return (orders)',
                'SELECT o.number, count(*) OVER () FROM ordering_order o
                 WHERE '.Sql::GENERATED_ORDER." AND EXISTS (SELECT 1 FROM ordering_order_return r WHERE r.order_id = o.id AND r.registered_at <= CAST(:anchor AS timestamptz))
                   AND (SELECT array_agg(r.refund_amount ORDER BY r.sequence) FROM ordering_order_return r WHERE r.order_id = o.id AND r.registered_at <= CAST(:anchor AS timestamptz))
                       IS DISTINCT FROM (SELECT array_agg(-c.total_gross ORDER BY c.issued_at, c.sequence) FROM invoicing_invoice c WHERE c.order_id = o.id AND c.kind = 'KOR' AND c.correction_kind = 'return')
                 ORDER BY o.number", $parameters),
            // D14: KSeF is on from KSEF_FROM; before it a document is off, from it accepted with the reference and the number of the fake KSeF.
            ...$this->listed('A document of the generator has not the KSeF state of its date (off before KSeF was turned on, accepted with a reference and a number after) (documents)',
                'SELECT i.number, count(*) OVER () FROM invoicing_invoice i JOIN ordering_order o ON o.id = i.order_id
                 WHERE '.Sql::GENERATED_ORDER." AND i.demo
                   AND (i.ksef_status IS DISTINCT FROM (CASE WHEN (CASE WHEN i.kind = 'VAT' THEN i.issued_at < CAST(:ksef_from AS timestamptz) ELSE (SELECT v.ksef_status = 'off' FROM invoicing_invoice v WHERE v.id = i.corrected_invoice_id) END)
                            THEN 'off' ELSE 'accepted' END)
                        OR (i.ksef_status = 'accepted' AND (i.ksef_reference IS NULL OR i.ksef_number IS NULL OR i.ksef_accepted_at IS NULL))
                        OR (i.ksef_status = 'off' AND (i.ksef_reference IS NOT NULL OR i.ksef_number IS NOT NULL OR i.ksef_accepted_at IS NOT NULL)))
                 ORDER BY i.number", $parameters),
            ...$this->listed('A series of documents has a gap, a repeated number or a number not of its series and sequence (series)',
                'SELECT series, count(*) OVER () FROM invoicing_invoice GROUP BY series
                 HAVING count(*) <> max(sequence) OR min(sequence) <> 1 OR count(DISTINCT sequence) <> count(*)
                     OR bool_or(number <> '.InvoicesLoader::number('series', 'sequence').')
                 ORDER BY series', []),
        ];
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function listed(string $what, string $query, array $parameters): array
    {
        $items = [];
        $total = 0;
        foreach ($this->connection->fetchAllNumeric($query.' LIMIT '.(Listing::SHOWN + 1), $parameters) as $row) {
            $items[] = Sql::string($row[0]);
            $total = Sql::int($row[1]);
        }

        return Listing::counted($what, $items, $total);
    }
}
