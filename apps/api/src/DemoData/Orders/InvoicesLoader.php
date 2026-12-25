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
 * its invoice, a returned one also the correction of its return. Nothing else is written: no event, no e-mail.
 *
 * The KSeF state and the buyer follow the rules of the shop (D14), not rules of the demo: KSeF is on from KSEF_FROM (a
 * constant history of the settings, 1.04.2026 in Warsaw). A document issued before it is `off`; a later one is `accepted`
 * as the fake KSeF (FakeKsefGateway of Invoicing) answers a document sent at its issue: the reference of the sending (its moment in
 * UTC, the NIP of the seller, 12 hexadecimal characters of md5 of the seed and the order), the number of KSeF (KsefNumber:
 * the day of the acceptance in Warsaw and the CRC-8, which a function of the schema pg_temp computes in the transaction,
 * from a table PHP computes with the same polynomial) and the acceptance KSEF_PROCESSING_SECONDS later. The version is what the
 * real path leaves (queued, sent, accepted: 3; a correction of the invoice adds 1). The correction of an `off` invoice is
 * `off`, of an accepted one `accepted`, sent at the return. There is no queued, pending, waiting or rejected document: the
 * first two last seconds, the others need rejections the generator does not simulate. A buyer with billing details of a
 * company is a company with its NIP (also in buyer_nip), another is the person of the contact; a correction has the buyer
 * of its invoice.
 *
 *
 * The documents are the ones Invoicing issues on the real path (a test compares them with the aggregate): the invoice
 * is issued at the shipment, sold on its day in Warsaw, with the buyer of the contact and address of the order (an order
 * to a pickup point has no shipping address: its billing details, the address of the contact, give it), a line per line
 * of the order in its position (the name of the product and its variant, the unit gross after the promotion, the rate,
 * the discount of the code and the gross after it), after them a line "Dostawa: <method>" per share of the delivery
 * (one piece at the gross of the share, from the highest rate; none for a free delivery) and the sums by rate in the
 * order the rates first appear, the net of a sum by the rule of
 * PriceBreakdown (half up, in integers). Every return has its correction, issued at the return, as
 * Invoice::correctReturn() computes it (D7): its returned pieces as lines with the opposite sign (the gross of a line is
 * the value of the pieces returned after it less before it, by the rule of Order::refundOf()), the lines of the delivery
 * with the return that closes every piece, and per rate the gross back with the VAT of the gross that stays after the
 * return less the VAT of the gross that stayed before it; the invoice has the version the corrections give it (one
 * each).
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
    /** The moment the shop turns KSeF on in the history of the generator (spec D14): 1.04.2026 00:00 in Warsaw. */
    public const string KSEF_FROM = '2026-04-01 00:00:00';
    /** FakeKsefGateway::PROCESSING_SECONDS (Invoicing is outside the module; InvoiceStepTest ties them). */
    public const int KSEF_PROCESSING_SECONDS = 2;
    /** The versions of an invoice and a correction accepted in KSeF: issued (queued), sent (pending), accepted. */
    private const int ACCEPTED_VERSION = 3;
    /** The returns to correct with their invoices, written by correctionDocuments() and dropped at the commit. */
    private const string CORRECTION_DOCUMENTS = 'pg_temp.demo_correction_documents';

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
        $parameters = [
            'orders' => $context->profile->orders, 'seed' => $context->namespace, 'zone' => self::ZONE,
            'ksef_from' => (new \DateTimeImmutable(self::KSEF_FROM, new \DateTimeZone(self::ZONE)))->format(\DATE_ATOM),
            'processing' => self::KSEF_PROCESSING_SECONDS,
        ];

        return $this->connection->transactional(function () use ($parameters): array {
            $this->copy->relaxDurability();
            // The CTEs of the statements below have no statistics: the planner takes the millions of orders for tens of thousands and
            // joins them in nested loops, which never ends on the profile server. Hash joins read each set once.
            $this->connection->executeStatement('SET LOCAL enable_nestloop = off');
            // The orders are fresh from COPY: without their statistics the joins below become nested loops over whole tables.
            foreach (['ordering_order', 'ordering_order_line', 'ordering_order_return', 'invoicing_invoice'] as $table) {
                $this->connection->executeStatement('ANALYZE '.$table);
            }
            $counts = $this->connection->fetchAllKeyValue(
                'SELECT series, count(*) FROM (
                     SELECT '.self::series('FV', 'o.shipped_at').' AS series FROM ordering_order o WHERE '.self::ORDERS.'
                     UNION ALL
                     SELECT '.self::series('KOR', 'r.registered_at').' FROM ordering_order o JOIN ordering_order_return r ON r.order_id = o.id WHERE '.self::ORDERS.'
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

            $this->connection->executeStatement(self::ksefFunction());
            $this->profiles($parameters['orders']);
            $invoices = (int) $this->connection->executeStatement(self::invoices(), $parameters);
            // The returns to correct go to a temporary table with its own statistics, and the invoices just written get
            // theirs: estimated from their joins (an id computed from the order) the returns are one row, and the planner
            // then joins the returns with themselves in nested loops, quadratic in the 600 000 returns of the profile server.
            $this->connection->executeStatement('ANALYZE invoicing_invoice');
            // ON COMMIT DROP ends it with a transaction of its own; inside the transaction of a caller (a savepoint) it stays
            // until that one ends, so a repeated run in the same session drops it first.
            $this->connection->executeStatement('DROP TABLE IF EXISTS '.self::CORRECTION_DOCUMENTS);
            $this->connection->executeStatement(self::correctionDocuments(), $parameters);
            $this->connection->executeStatement('ANALYZE '.self::CORRECTION_DOCUMENTS);
            $corrections = (int) $this->connection->executeStatement(self::corrections(), $parameters + ['reason' => self::RETURN_REASON]);

            return ['invoices' => $invoices, 'corrections' => $corrections];
        });
    }

    /**
     * The remembered billing details of the accounts that buy as a company (Invoicing, F4): the company of their orders,
     * as at the first of them. Idempotent: a repeated run writes the same rows.
     */
    private function profiles(int $orders): void
    {
        $this->connection->executeStatement(
            "INSERT INTO invoicing_billing_profile (customer_id, type, name, nip, street, postal_code, city, updated_at, checked_at)
             SELECT DISTINCT ON (o.customer_id) o.customer_id, 'company', o.billing_details->>'name', o.billing_details->>'nip',
                    o.billing_details->>'street', o.billing_details->>'postalCode', o.billing_details->>'city', o.placed_at, o.placed_at
             FROM ordering_order o
             WHERE ".Sql::GENERATED_ORDER." AND o.demo AND o.customer_id IS NOT NULL AND o.billing_details->>'type' = 'company'
             ORDER BY o.customer_id, o.placed_at, o.id
             ON CONFLICT (customer_id) DO UPDATE SET type = excluded.type, name = excluded.name, nip = excluded.nip, street = excluded.street,
                 postal_code = excluded.postal_code, city = excluded.city, updated_at = excluded.updated_at, checked_at = excluded.checked_at",
            ['orders' => $orders],
        );
    }

    /**
     * pg_temp.ksef_number(nip, accepted, technical): KsefNumber::of in SQL, the CRC-8 (polynomial 0x07, initial 0x00) by
     * a table of its 256 values. The function lives in the schema pg_temp of the session, until the connection closes.
     */
    private static function ksefFunction(): string
    {
        $table = [];
        for ($byte = 0; $byte < 256; ++$byte) {
            $crc = $byte;
            for ($bit = 0; $bit < 8; ++$bit) {
                $crc = 0 !== ($crc & 0x80) ? (($crc << 1) ^ 0x07) & 0xFF : ($crc << 1) & 0xFF;
            }
            $table[] = $crc;
        }

        return 'CREATE OR REPLACE FUNCTION pg_temp.ksef_number(nip text, accepted timestamptz, technical text) RETURNS text LANGUAGE plpgsql IMMUTABLE AS $f$
            DECLARE
                crc_table int[] := ARRAY['.implode(',', $table).'];
                body text := nip || \'-\' || to_char(accepted AT TIME ZONE \''.self::ZONE.'\', \'YYYYMMDD\') || \'-\' || technical;
                bytes bytea := convert_to(body, \'UTF8\');
                crc int := 0;
            BEGIN
                FOR i IN 0..length(bytes) - 1 LOOP
                    crc := crc_table[(crc # get_byte(bytes, i)) + 1];
                END LOOP;
                RETURN body || \'-\' || upper(lpad(to_hex(crc), 2, \'0\'));
            END
            $f$';
    }

    /** The reference of a sending at a moment (FakeKsefGateway::submit): its moment in UTC, the NIP of the seller, the technical part. */
    private static function reference(string $moment, string $nip, string $technical): string
    {
        return \sprintf("to_char(date_trunc('second', %s) AT TIME ZONE 'UTC', 'YYYYMMDDHH24MISS') || '-' || (%s) || '-' || (%s)", $moment, $nip, $technical);
    }

    /** The moment KSeF accepts a document sent at a moment: the sending (to the second) and PROCESSING_SECONDS. */
    private static function accepted(string $moment): string
    {
        return \sprintf("date_trunc('second', %s) + CAST(:processing AS int) * interval '1 second'", $moment);
    }

    /** The 12 hexadecimal characters of a document, from md5 of the seed, the kind and the order. */
    private static function technical(string $kind, string $order): string
    {
        return \sprintf("upper(substr(md5(CAST(:seed AS text) || ':ksef:%s:' || %s::text), 1, 12))", $kind, $order);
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
                    buyer_nip, buyer_email, personal_data_removed, ksef_status, ksef_reference, ksef_number, ksef_accepted_at, version)
                WITH documents AS (
                    SELECT o.*, '.self::series('FV', 'o.shipped_at').' AS series FROM ordering_order o WHERE '.self::ORDERS.'
                ), numbered AS (
                    SELECT d.*, row_number() OVER (PARTITION BY d.series ORDER BY d.shipped_at, d.id) + coalesce(m.last, 0) AS sequence,
                           d.shipped_at >= CAST(:ksef_from AS timestamptz) AS ksef, '.self::technical('invoice', 'd.id').' AS technical,
                           d.billing_details->>\'type\' = \'company\' AS company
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
                       CASE WHEN n.company
                            THEN jsonb_build_object('type', 'company', 'name', n.billing_details->>'name', 'nip', n.billing_details->>'nip',
                                                    'street', n.billing_details->>'street', 'postalCode', n.billing_details->>'postalCode',
                                                    'city', n.billing_details->>'city', 'country', n.country)
                            ELSE jsonb_build_object('type', 'person', 'name', n.full_name, 'nip', NULL,
                                                    'street', coalesce(n.street, n.billing_details->>'street'), 'postalCode', coalesce(n.postal_code, n.billing_details->>'postalCode'),
                                                    'city', coalesce(n.city, n.billing_details->>'city'), 'country', n.country) END,
                       lr.lines, rr.rates, NULL, NULL, rr.gross, rr.net, rr.gross - rr.net,
                       CASE WHEN n.company THEN n.billing_details->>'nip' END, n.email, false,
                       CASE WHEN n.ksef THEN 'accepted' ELSE 'off' END,
                       CASE WHEN n.ksef THEN ".self::reference('n.shipped_at', 's.seller_nip', 'n.technical').' END,
                       CASE WHEN n.ksef THEN pg_temp.ksef_number(s.seller_nip, '.self::accepted('n.shipped_at').', n.technical) END,
                       CASE WHEN n.ksef THEN '.self::accepted('n.shipped_at').' END,
                       CASE WHEN n.ksef THEN '.self::ACCEPTED_VERSION.' ELSE 1 END + (SELECT count(*) FROM ordering_order_return r WHERE r.order_id = n.id)
                FROM numbered n
                JOIN line_rows lr ON lr.order_id = n.id
                JOIN rate_rows rr ON rr.order_id = n.id
                CROSS JOIN configuration_shop_settings s';
    }

    private static function correctionDocuments(): string
    {
        return 'CREATE TEMPORARY TABLE demo_correction_documents ON COMMIT DROP AS
                    SELECT i.*, r.id AS return_id, r.sequence AS return_sequence, r.registered_at, r.lines AS returned, o.status = \'returned\' AND r.sequence = (SELECT max(x.sequence) FROM ordering_order_return x WHERE x.order_id = o.id) AS closing,
                           '.self::series('KOR', 'r.registered_at').' AS correction_series
                    FROM ordering_order o JOIN ordering_order_return r ON r.order_id = o.id JOIN invoicing_invoice i ON i.order_id = o.id AND i.kind = \'VAT\'
                    WHERE '.Sql::GENERATED_ORDER.' AND o.demo AND o.shipped_at IS NOT NULL
                      AND i.id = '.self::invoiceId('o', 'o.shipped_at')."
                      AND NOT EXISTS (SELECT 1 FROM invoicing_invoice c WHERE c.order_id = o.id AND c.kind = 'KOR')";
    }

    /**
     * The corrections of the returns (see the class), one per return in the order of the returns of its order, from the
     * invoice of the order issued by the statement before, with the buyer of the invoice.
     */
    private static function corrections(): string
    {
        $value = static fn (string $pieces): string => \sprintf('(2 * p.line_gross * %s + p.ordered) / (2 * p.ordered)', $pieces);
        $vat = static fn (string $gross): string => \sprintf('(%1$s - (2 * %1$s * 10000 + (10000 + c.rate)) / (2 * (10000 + c.rate)))', $gross);

        return 'INSERT INTO invoicing_invoice (id, kind, correction_kind, series, sequence, number, order_id, order_number, order_placed_at, customer_id, demo,
                    issued_at, sale_date, paid_at, seller, buyer, lines, rates, corrected_invoice_id, correction_reason, total_gross, total_net, total_vat,
                    buyer_nip, buyer_email, personal_data_removed, ksef_status, ksef_reference, ksef_number, ksef_accepted_at, version)
                WITH documents AS (
                    SELECT * FROM '.self::CORRECTION_DOCUMENTS.'
                ), pieces AS (
                    -- The returned pieces of each line with those of the earlier returns of the order (Order::refundOf() of after less before).
                    SELECT p.*, '.$value('p.after').' - '.$value('(p.after - p.quantity)')." AS gross
                    FROM (
                        SELECT d.return_id, d.order_id, l.position, l.vat_rate_bp AS rate, l.unit_gross, l.quantity AS ordered, l.line_gross,
                               CASE WHEN l.variant_label = '' THEN l.product_name ELSE l.product_name || ', ' || l.variant_label END AS name, q.quantity,
                               sum(q.quantity) OVER (PARTITION BY d.order_id, l.variant_id ORDER BY d.return_sequence) AS after
                        FROM documents d CROSS JOIN LATERAL jsonb_to_recordset(d.returned) AS q(\"variantId\" uuid, quantity int)
                        JOIN ordering_order_line l ON l.order_id = d.order_id AND l.variant_id = q.\"variantId\"
                    ) p
                ), corrected AS (
                    SELECT p.return_id, p.order_id, p.position, p.rate, p.gross,
                           jsonb_build_object('name', p.name, 'quantity', -p.quantity, 'unitGross', p.unit_gross, 'rateBp', p.rate,
                                              'discount', -(p.unit_gross * p.quantity - p.gross), 'gross', -p.gross) AS line
                    FROM pieces p
                    UNION ALL
                    -- The delivery comes back with the return that closes every piece: a line per share, from the highest rate.
                    SELECT d.return_id, d.order_id, ".self::DELIVERY_POSITION." - v.vat_rate_bp, v.vat_rate_bp, v.gross,
                           jsonb_build_object('name', 'Dostawa: ' || o.delivery_method_name, 'quantity', -1, 'unitGross', v.gross, 'rateBp', v.vat_rate_bp, 'discount', 0, 'gross', -v.gross)
                    FROM documents d JOIN ordering_order o ON o.id = d.order_id JOIN ordering_order_delivery_vat v ON v.order_id = d.order_id
                    WHERE d.closing
                ), by_rate AS (
                    -- The gross back per rate, and the gross of the rate of the invoice that stays after the return.
                    SELECT c.*, CAST(CAST(inv.gross AS bigint) - sum(c.gross) OVER (PARTITION BY c.order_id, c.rate ORDER BY d.return_sequence) AS bigint) AS after
                    FROM (SELECT return_id, order_id, rate, CAST(sum(gross) AS bigint) AS gross, min(position) AS first FROM corrected GROUP BY return_id, order_id, rate) c
                    JOIN documents d ON d.return_id = c.return_id
                    CROSS JOIN LATERAL (SELECT e->>'gross' AS gross FROM jsonb_array_elements(d.rates) e WHERE CAST(e->>'rateBp' AS int) = c.rate) inv
                ), rate_rows AS (
                    SELECT c.return_id, jsonb_agg(jsonb_build_object('rateBp', c.rate, 'gross', -c.gross, 'net', -c.gross - (".$vat('c.after').' - '.$vat('(c.after + c.gross)')."), 'vat', ".$vat('c.after').' - '.$vat('(c.after + c.gross)').') ORDER BY c.first) AS rates,
                           CAST(-sum(c.gross) AS bigint) AS gross, CAST(sum('.$vat('c.after').' - '.$vat('(c.after + c.gross)').') AS bigint) AS vat
                    FROM by_rate c GROUP BY c.return_id
                ), line_rows AS (
                    SELECT c.return_id, jsonb_agg(c.line ORDER BY c.position) AS lines FROM corrected c GROUP BY c.return_id
                ), numbered AS (
                    SELECT d.*, row_number() OVER (PARTITION BY d.correction_series ORDER BY d.registered_at, d.order_id, d.return_sequence) + coalesce(m.last, 0) AS correction_sequence
                    FROM documents d LEFT JOIN (SELECT series, max(sequence) AS last FROM invoicing_invoice GROUP BY series) m ON m.series = d.correction_series
                )
                SELECT '.Sql::uuidV7('n.registered_at', "md5(CAST(:seed AS text) || ':correction:' || n.return_id::text)").", 'KOR', 'return', n.correction_series, n.correction_sequence,
                       ".self::number('n.correction_series', 'n.correction_sequence').",
                       n.order_id, n.order_number, n.order_placed_at, n.customer_id, true,
                       n.registered_at, n.sale_date, n.paid_at, n.seller, n.buyer,
                       lr.lines, rr.rates,
                       n.id, :reason, rr.gross, rr.gross - rr.vat, rr.vat,
                       n.buyer_nip, n.buyer_email, false,
                       CASE WHEN n.ksef_status = 'accepted' THEN 'accepted' ELSE 'off' END,
                       CASE WHEN n.ksef_status = 'accepted' THEN ".self::reference('n.registered_at', "n.seller->>'nip'", self::technical('correction', 'n.return_id'))." END,
                       CASE WHEN n.ksef_status = 'accepted' THEN pg_temp.ksef_number(n.seller->>'nip', ".self::accepted('n.registered_at').', '.self::technical('correction', 'n.return_id').") END,
                       CASE WHEN n.ksef_status = 'accepted' THEN ".self::accepted('n.registered_at')." END,
                       CASE WHEN n.ksef_status = 'accepted' THEN ".self::ACCEPTED_VERSION.' ELSE 1 END
                FROM numbered n
                JOIN line_rows lr ON lr.return_id = n.return_id
                JOIN rate_rows rr ON rr.return_id = n.return_id';
    }
}
