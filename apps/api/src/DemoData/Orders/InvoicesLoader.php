<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\DemoData\Copy\CopyWriter;
use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * Step 9 of the generator (docs/features/invoicing/spec.md, D14; docs/features/demo-data/spec.md, "Dokumenty"): the
 * documents of the generated orders as one pass of SQL over the loaded orders, after every part of them. An order of
 * the generator (Sql::GENERATED_ORDER, demo) that was shipped (also delivered or returned) and has no document yet gets
 * its invoice, a returned one also the correction of its return. Nothing else is written: no event, no e-mail, KSeF
 * `off` (never sent).
 *
 * The documents are the ones Invoicing issues on the real path (a test compares them with the aggregate): the invoice
 * is issued at the shipment, sold on its day in Warsaw, with the buyer of the contact and address of the order (an order
 * to a pickup point has no shipping address: its billing details, the address of the contact, give it), a line per line
 * of the order in its position (the name of the product and its variant, the unit gross after the promotion, the rate,
 * the discount of the code and the gross after it), after them a line "Dostawa: <method>" per share of the delivery
 * (one piece at the gross of the share, from the highest rate; none for a free delivery) and the sums by rate in the
 * order the rates first appear, the net of a sum by the rule of
 * PriceBreakdown (half up, in integers). The generated returns are all whole (the refund is the total), so the
 * correction, issued at the return, has every line and sum of its invoice with the opposite sign (D7: the VAT of zero
 * less the VAT before), and the invoice has the version a correction gives it (2).
 *
 * The numbers: a series is the kind and the month of the issue in Warsaw. The statement takes the locks of the series
 * (pg_advisory_xact_lock(0x494E, crc32(series)), in alphabetical order, like PostgresInvoiceLocks of Invoicing) and
 * numbers the documents of a series by row_number() in the order of their issue, past the highest number the series
 * has, so a document issued in the running shop meanwhile waits for the step and then takes the next number: no gap and
 * no duplicate.
 *
 * Ids are UUID v7 of the issue with bits from md5 of the seed, the kind and the order.
 *
 * Table written: invoicing_invoice.
 */
final readonly class InvoicesLoader
{
    /** The lock namespace of a series of documents (the lock of PostgresInvoiceLocks; InvoiceStepTest ties them). */
    public const int SERIES_NAMESPACE = 0x494E;
    /** The position of the lines of the delivery after those of the order (a position of a line is below 100). */
    private const int DELIVERY_POSITION = 1_000_000;
    private const string RETURN_REASON = 'Zwrot towaru';
    private const string ZONE = 'Europe/Warsaw';

    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
    ) {
    }

    /**
     * @return array{invoices: int, corrections: int}
     *
     * @throws \RuntimeException when a series would pass its last number
     */
    public function load(RunContext $context): array
    {
        $parameters = ['orders' => $context->profile->orders, 'seed' => $context->namespace, 'zone' => self::ZONE];

        return $this->connection->transactional(function () use ($parameters): array {
            $this->copy->relaxDurability();
            // The orders are fresh from COPY: without their statistics the joins below become nested loops over whole tables.
            foreach (['ordering_order', 'ordering_order_line', 'invoicing_invoice'] as $table) {
                $this->connection->executeStatement('ANALYZE '.$table);
            }
            $counts = $this->connection->fetchAllKeyValue(
                'SELECT series, count(*) FROM (
                     SELECT '.self::series('FV', 'o.shipped_at').' AS series FROM ordering_order o WHERE '.self::ORDERS.'
                     UNION ALL
                     SELECT '.self::series('KOR', 'o.returned_at').' FROM ordering_order o WHERE '.self::ORDERS.' AND o.returned_at IS NOT NULL
                 ) documents GROUP BY series ORDER BY series',
                $parameters,
            );
            if ([] === $counts) {
                return ['invoices' => 0, 'corrections' => 0];
            }
            $series = array_map(Sql::string(...), array_keys($counts));
            // In the order of PostgresInvoiceLocks (bytes, not the collation of the database), so the two never deadlock.
            sort($series, \SORT_STRING);
            foreach ($series as $one) {
                $this->connection->executeStatement('SELECT pg_advisory_xact_lock(CAST(? AS int), CAST(? AS int))', [self::SERIES_NAMESPACE, self::lockKey($one)]);
            }

            $invoices = (int) $this->connection->executeStatement(self::invoices(), $parameters);
            $corrections = (int) $this->connection->executeStatement(self::corrections(), $parameters + ['reason' => self::RETURN_REASON]);

            return ['invoices' => $invoices, 'corrections' => $corrections];
        });
    }

    /**
     * The second key of the lock of a series: crc32 as a signed int, like PostgresInvoiceLocks.
     */
    public static function lockKey(string $series): int
    {
        $hash = crc32($series);

        return $hash > 0x7FFFFFFF ? $hash - 0x100000000 : $hash;
    }

    /** The orders that get documents (alias `o`): generated, shipped and without a document yet. */
    private const string ORDERS = Sql::GENERATED_ORDER.' AND o.demo AND o.shipped_at IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM invoicing_invoice d WHERE d.order_id = o.id)';

    /** The number of a document: `FV/<place>/<month>/<year>` of the series `FV/<year>/<month>` (InvoiceNumber of Invoicing). */
    public static function number(string $series, string $sequence): string
    {
        return \sprintf("split_part(%1\$s, '/', 1) || '/' || %2\$s || '/' || split_part(%1\$s, '/', 3) || '/' || split_part(%1\$s, '/', 2)", $series, $sequence);
    }

    private static function series(string $prefix, string $moment): string
    {
        return \sprintf("'%s/' || to_char(%s AT TIME ZONE :zone, 'YYYY/MM')", $prefix, $moment);
    }

    private static function invoiceId(string $order, string $moment): string
    {
        return Sql::uuidV7($moment, \sprintf("md5(CAST(:seed AS text) || ':invoice:' || %s.id::text)", $order));
    }

    private static function invoices(): string
    {
        $net = '(2 * r.gross * 10000 + (10000 + r.rate)) / (2 * (10000 + r.rate))';

        return 'INSERT INTO invoicing_invoice (id, kind, correction_kind, series, sequence, number, order_id, order_number, order_placed_at, customer_id, demo,
                    issued_at, sale_date, paid_at, seller, buyer, lines, rates, corrected_invoice_id, correction_reason, total_gross, total_net, total_vat,
                    buyer_nip, buyer_email, personal_data_removed, ksef_status, version)
                WITH documents AS (
                    SELECT o.*, '.self::series('FV', 'o.shipped_at').' AS series FROM ordering_order o WHERE '.self::ORDERS.'
                ), numbered AS (
                    SELECT d.*, row_number() OVER (PARTITION BY d.series ORDER BY d.shipped_at, d.id) + coalesce(m.last, 0) AS sequence
                    FROM documents d LEFT JOIN (SELECT series, max(sequence) AS last FROM invoicing_invoice GROUP BY series) m ON m.series = d.series
                ), invoiced AS (
                    SELECT l.order_id, l.position, l.vat_rate_bp AS rate, l.line_gross AS gross,
                           jsonb_build_object(
                               \'name\', CASE WHEN l.variant_label = \'\' THEN l.product_name ELSE l.product_name || \', \' || l.variant_label END,
                               \'quantity\', l.quantity, \'unitGross\', l.unit_gross, \'rateBp\', l.vat_rate_bp, \'discount\', l.discount_gross, \'gross\', l.line_gross
                           ) AS line
                    FROM ordering_order_line l JOIN documents d ON d.id = l.order_id
                    UNION ALL
                    -- A line of the delivery per share, after the lines, from the highest rate (InvoiceLine::delivery).
                    SELECT v.order_id, '.self::DELIVERY_POSITION.' - v.vat_rate_bp, v.vat_rate_bp, v.gross,
                           jsonb_build_object(\'name\', \'Dostawa: \' || d.delivery_method_name, \'quantity\', 1, \'unitGross\', v.gross, \'rateBp\', v.vat_rate_bp, \'discount\', 0, \'gross\', v.gross)
                    FROM ordering_order_delivery_vat v JOIN documents d ON d.id = v.order_id
                ), line_rows AS (
                    SELECT i.order_id, jsonb_agg(i.line ORDER BY i.position) AS lines FROM invoiced i GROUP BY i.order_id
                ), rate_rows AS (
                    SELECT r.order_id,
                           jsonb_agg(jsonb_build_object(\'rateBp\', r.rate, \'gross\', r.gross, \'net\', '.$net.', \'vat\', r.gross - '.$net.') ORDER BY r.first) AS rates,
                           CAST(sum(r.gross) AS bigint) AS gross, CAST(sum('.$net.') AS bigint) AS net
                    FROM (
                        SELECT i.order_id, i.rate, CAST(sum(i.gross) AS bigint) AS gross, min(i.position) AS first
                        FROM invoiced i GROUP BY i.order_id, i.rate
                    ) r GROUP BY r.order_id
                )
                SELECT '.self::invoiceId('n', 'n.shipped_at').", 'VAT', NULL, n.series, n.sequence, ".self::number('n.series', 'n.sequence').",
                       n.id, n.number, n.placed_at, n.customer_id, true,
                       n.shipped_at, CAST(n.shipped_at AT TIME ZONE :zone AS date), n.paid_at,
                       jsonb_build_object('name', s.seller_name, 'nip', s.seller_nip, 'street', s.seller_street, 'postalCode', s.seller_postal_code, 'city', s.seller_city, 'country', 'PL'),
                       jsonb_build_object('type', 'person', 'name', n.full_name, 'nip', NULL,
                                          'street', coalesce(n.street, n.billing_details->>'street'), 'postalCode', coalesce(n.postal_code, n.billing_details->>'postalCode'),
                                          'city', coalesce(n.city, n.billing_details->>'city'), 'country', n.country),
                       lr.lines, rr.rates, NULL, NULL, rr.gross, rr.net, rr.gross - rr.net,
                       NULL, n.email, false, 'off', CASE WHEN n.returned_at IS NULL THEN 1 ELSE 2 END
                FROM numbered n
                JOIN line_rows lr ON lr.order_id = n.id
                JOIN rate_rows rr ON rr.order_id = n.id
                CROSS JOIN configuration_shop_settings s";
    }

    /**
     * The corrections of the returns: every line and sum of the invoice of the order, issued by the statement before,
     * with the opposite sign.
     */
    private static function corrections(): string
    {
        return 'INSERT INTO invoicing_invoice (id, kind, correction_kind, series, sequence, number, order_id, order_number, order_placed_at, customer_id, demo,
                    issued_at, sale_date, paid_at, seller, buyer, lines, rates, corrected_invoice_id, correction_reason, total_gross, total_net, total_vat,
                    buyer_nip, buyer_email, personal_data_removed, ksef_status, version)
                WITH documents AS (
                    SELECT i.*, o.returned_at, '.self::series('KOR', 'o.returned_at').' AS correction_series
                    FROM ordering_order o JOIN invoicing_invoice i ON i.order_id = o.id AND i.kind = \'VAT\'
                    WHERE '.Sql::GENERATED_ORDER.' AND o.demo AND o.returned_at IS NOT NULL
                      AND i.id = '.self::invoiceId('o', 'o.shipped_at')."
                      AND NOT EXISTS (SELECT 1 FROM invoicing_invoice c WHERE c.order_id = o.id AND c.kind = 'KOR')
                ), numbered AS (
                    SELECT d.*, row_number() OVER (PARTITION BY d.correction_series ORDER BY d.returned_at, d.order_id) + coalesce(m.last, 0) AS correction_sequence
                    FROM documents d LEFT JOIN (SELECT series, max(sequence) AS last FROM invoicing_invoice GROUP BY series) m ON m.series = d.correction_series
                )
                SELECT ".Sql::uuidV7('n.returned_at', "md5(CAST(:seed AS text) || ':correction:' || n.order_id::text)").", 'KOR', 'return', n.correction_series, n.correction_sequence,
                       ".self::number('n.correction_series', 'n.correction_sequence').",
                       n.order_id, n.order_number, n.order_placed_at, n.customer_id, true,
                       n.returned_at, n.sale_date, n.paid_at, n.seller, n.buyer,
                       (SELECT jsonb_agg(jsonb_build_object('name', e->'name', 'quantity', -CAST(e->>'quantity' AS int), 'unitGross', e->'unitGross', 'rateBp', e->'rateBp',
                                                            'discount', -CAST(e->>'discount' AS bigint), 'gross', -CAST(e->>'gross' AS bigint)) ORDER BY p)
                        FROM jsonb_array_elements(n.lines) WITH ORDINALITY AS x(e, p)),
                       (SELECT jsonb_agg(jsonb_build_object('rateBp', e->'rateBp', 'gross', -CAST(e->>'gross' AS bigint), 'net', -CAST(e->>'net' AS bigint), 'vat', -CAST(e->>'vat' AS bigint)) ORDER BY p)
                        FROM jsonb_array_elements(n.rates) WITH ORDINALITY AS x(e, p)),
                       n.id, :reason, -n.total_gross, -n.total_net, -n.total_vat,
                       NULL, n.buyer_email, false, 'off', 1
                FROM numbered n";
    }
}
