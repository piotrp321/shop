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
        $parameters = ['orders' => $context->profile->orders, 'anchor' => $context->anchor->format(\DateTimeInterface::ATOM)];

        return [
            ...$this->listed('A shipped order of the generator has no single invoice of its total (orders)',
                "SELECT o.number, count(*) OVER () FROM ordering_order o
                 LEFT JOIN (SELECT order_id, count(*) AS invoices, min(total_gross) AS gross FROM invoicing_invoice WHERE kind = 'VAT' AND issued_at <= CAST(:anchor AS timestamptz) GROUP BY order_id) i ON i.order_id = o.id
                 WHERE ".Sql::GENERATED_ORDER.' AND o.shipped_at <= CAST(:anchor AS timestamptz)
                   AND (i.invoices IS DISTINCT FROM 1 OR i.gross <> o.total_gross)
                 ORDER BY o.number', $parameters),
            ...$this->listed('A returned order of the generator has no correction of its return (orders)',
                'SELECT o.number, count(*) OVER () FROM ordering_order o
                 WHERE '.Sql::GENERATED_ORDER." AND o.returned_at <= CAST(:anchor AS timestamptz)
                   AND NOT EXISTS (SELECT 1 FROM invoicing_invoice c WHERE c.order_id = o.id AND c.kind = 'KOR' AND c.correction_kind = 'return' AND c.total_gross = -(SELECT sum(r.refund_amount) FROM ordering_order_return r WHERE r.order_id = o.id))
                 ORDER BY o.number", $parameters),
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
