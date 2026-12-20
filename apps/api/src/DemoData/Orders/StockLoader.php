<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\DemoData\Copy\CopyWriter;
use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use App\Ordering\Domain\OrderNumber;
use Doctrine\DBAL\Connection;

/**
 * Steps 6 and 7 of the generator (spec: "Stany po zamówieniach", P4): the stock, the reservations and the stock
 * movements as one pass of SQL over the loaded orders, and the number sequence past the range of the generator.
 *
 * Only the orders of the generator (the number index, the number less the first number, below the orders of the profile:
 * an order of a customer placed in the shop while the generator runs has its reservation from the shop and is left alone)
 * and only those placed after the start of the 90 days before the anchor leave reservations and movements (the older
 * ones, also one placed at that very moment, which is the moment of the opening balance, are as if archived):
 * a paid order an active reservation (key = the id of the order, its lines), a shipped one (also delivered or returned)
 * a committed one, a cancelled one a released one. A variant with such orders starts the window with the opening
 * balance (a receipt of the source `seed`, reference `opening:<variantId>`), then the reservation at the placement, the
 * commit at the shipment or the release at the cancellation (source `system`, reference = the key of the reservation),
 * with the values after each from running sums in the order of the moments and ids. Its physical stock is a quantity
 * from a hash of the seed and the variant, but never below the peak of its reservations active at one time in the
 * window, so no movement breaks physical >= reserved; the opening balance is that stock plus what the window
 * committed, and the last movement is the stock. A variant without orders in the window gets the quantity of the hash
 * as its opening receipt, or, for about 8% of them, an empty record without movements (like CreateEmptyStock). Every
 * variant without a stock record gets one, with its product.
 *
 * The stock lies in 100 warehouses MAG-001 to MAG-100 with the priorities 1 to 100 (docs/features/warehouses/spec.md,
 * X2; fixed ids, so a second run finds them): a variant with units lies in 1, 2 or 3 of them (60/30/10, from a hash of
 * the seed and the variant), the first of them by priority holds the larger share of the stock and every unit the
 * window committed, and the others an equal share (a share of 0 leaves the warehouse out). Each warehouse opens with
 * its own receipt (`opening:<variantId>` in the first, `opening:<variantId>:<code>` in the others), the commits take
 * from the first one, as the rule R1 would, and a reservation and a release name no warehouse.
 *
 * Then 1000 stock transfers (fewer only when the variants run out of units) between the warehouses (docs/features/stock-transfers/spec.md, "Dane demo"): 70%
 * received, 10% in transit, 10% created, 10% cancelled (half of them after the dispatch), 1 to 20 lines of 1 to 3 units,
 * created in the first 80 days of the window. Each variant of this run that has units takes part from one warehouse
 * it lies in, and all its lines together move at most its units there and at most the least units it had available
 * (physical less reserved) at any point of its history, so every state of the history keeps physical >= reserved and
 * the units in transit leave the stock available >= 0. The dispatch moves the units out of the source
 * (`transfer_out`), the receipt into the destination and a cancellation in transit back into the source
 * (`transfer_in`), with the number of the transfer as reference and the source `seed`; the warehouses and the stock
 * records follow, and the values after each movement of those variants are the running sums again. A second run finds
 * no variant without a record, so it adds no transfer.
 *
 * A return of an order of the window restocked by the warehouse adds a receipt of the pieces fit for sale into the first
 * warehouse of the variant at the restock (source `staff`, reference `return:<returnId>:<variantId>`, the note and the
 * staff member as CommandBusReturnedStock gives them); the stock of such a variant is its quantity plus what came back,
 * and the opening balance less it, so the history before the receipts keeps physical >= reserved too.
 *
 * Ids of movements are UUID v7 of their moment with bits from md5 of the seed, the kind, the reference and the variant.
 *
 * Tables written: inventory_warehouse, inventory_reservation, inventory_reservation_line, inventory_stock_movement,
 * inventory_stock_item, inventory_warehouse_stock, inventory_stock_transfer, inventory_stock_transfer_line.
 */
final readonly class StockLoader
{
    public const int WINDOW_DAYS = 90;
    /** Of every 100 variants without orders in the window, this many have no stock. */
    public const int EMPTY_PERCENT = 8;
    /** The cities that name the warehouses MAG-001 to MAG-100, in that order. */
    private const array CITIES = [
        'Warszawa', 'Kraków', 'Wrocław', 'Łódź', 'Poznań', 'Gdańsk', 'Szczecin', 'Bydgoszcz', 'Lublin', 'Białystok',
        'Katowice', 'Gdynia', 'Częstochowa', 'Radom', 'Rzeszów', 'Toruń', 'Sosnowiec', 'Kielce', 'Gliwice', 'Olsztyn',
        'Zabrze', 'Bielsko-Biała', 'Bytom', 'Zielona Góra', 'Rybnik', 'Ruda Śląska', 'Opole', 'Tychy', 'Gorzów Wielkopolski', 'Elbląg',
        'Płock', 'Dąbrowa Górnicza', 'Wałbrzych', 'Włocławek', 'Tarnów', 'Chorzów', 'Koszalin', 'Kalisz', 'Legnica', 'Grudziądz',
        'Jaworzno', 'Słupsk', 'Jastrzębie-Zdrój', 'Nowy Sącz', 'Jelenia Góra', 'Siedlce', 'Mysłowice', 'Konin', 'Piła', 'Piotrków Trybunalski',
        'Inowrocław', 'Lubin', 'Ostrów Wielkopolski', 'Suwałki', 'Stargard', 'Gniezno', 'Ostrowiec Świętokrzyski', 'Siemianowice Śląskie', 'Głogów', 'Pabianice',
        'Leszno', 'Żory', 'Zamość', 'Pruszków', 'Łomża', 'Ełk', 'Tomaszów Mazowiecki', 'Chełm', 'Mielec', 'Kędzierzyn-Koźle',
        'Przemyśl', 'Stalowa Wola', 'Tczew', 'Biała Podlaska', 'Bełchatów', 'Świdnica', 'Będzin', 'Zgierz', 'Piekary Śląskie', 'Racibórz',
        'Legionowo', 'Ostrołęka', 'Świętochłowice', 'Wejherowo', 'Zawiercie', 'Starachowice', 'Skierniewice', 'Tarnobrzeg', 'Puławy', 'Kołobrzeg',
        'Krosno', 'Radomsko', 'Otwock', 'Skarżysko-Kamienna', 'Ciechanów', 'Kutno', 'Sieradz', 'Zduńska Wola', 'Świnoujście', 'Bolesławiec',
    ];
    /** The id of the warehouse number n (1 to 100): fixed, not from the seed, so another seed finds the same warehouses. */
    private const string WAREHOUSE_ID = "CAST('0193a000-0000-7000-9000-' || lpad(CAST(%s AS text), 12, '0') AS uuid)";
    private const string GENERATED = Sql::GENERATED_ORDER;
    public const int TRANSFERS = 1000;
    /** The transfers are created in the first days of the window, so each of them ends before the anchor. */
    private const int TRANSFER_DAYS = 80;
    /** A 28-bit number from the hexadecimal digits of the hash from the given position. */
    private const string HASH_INT = "CAST(CAST('x' || substr(%s, %d, 7) AS bit(28)) AS int)";

    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
    ) {
    }

    /**
     * @return array{reservations: int, movements: int, items: int, transfers: int}
     */
    public function load(RunContext $context): array
    {
        $parameters = [
            'orders' => $context->profile->orders,
            'start' => $context->anchor->modify(\sprintf('-%d days', self::WINDOW_DAYS))->format('Y-m-d H:i:sP'),
            'seed' => $context->namespace,
        ];

        return $this->connection->transactional(function () use ($parameters): array {
            $this->copy->relaxDurability();
            $this->connection->executeStatement('DROP TABLE IF EXISTS demo_stock_line, demo_stock_event, demo_stock_variant, demo_stock_place');
            // The warehouses, as a second run (or the panel) left them if they are there.
            $this->connection->executeStatement(
                'INSERT INTO inventory_warehouse (id, code, name, priority, version)
                 SELECT '.\sprintf(self::WAREHOUSE_ID, 'c.n').", 'MAG-' || lpad(CAST(c.n AS text), 3, '0'), 'Magazyn ' || c.city, c.n, 1
                 FROM unnest(CAST(:cities AS text[])) WITH ORDINALITY AS c(city, n)
                 ON CONFLICT (id) DO NOTHING",
                ['cities' => '{'.implode(',', array_map(static fn (string $city): string => '"'.$city.'"', self::CITIES)).'}'],
            );

            $reservations = (int) $this->connection->executeStatement(
                "INSERT INTO inventory_reservation (reservation_key, status, created_at, updated_at)
                 SELECT o.id::text, CASE o.status WHEN 'paid' THEN 'active' WHEN 'cancelled' THEN 'released' ELSE 'committed' END, o.placed_at,
                        CASE o.status WHEN 'paid' THEN o.placed_at WHEN 'cancelled' THEN o.cancelled_at ELSE o.shipped_at END
                 FROM ordering_order o WHERE o.placed_at > CAST(:start AS timestamptz) AND ".self::GENERATED,
                $parameters,
            );
            // The lines of the orders of the window, read once for the reservation lines and the movements.
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_line AS
                 SELECT o.id::text AS reference, l.variant_id, l.quantity, o.placed_at, o.shipped_at, o.cancelled_at
                 FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id
                 WHERE o.placed_at > CAST(:start AS timestamptz) AND '.self::GENERATED,
                $parameters,
            );
            // A temporary table has no statistics of its columns until ANALYZE (autovacuum never sees it): without them the
            // planner guesses how selective the joins and groupings over the millions of rows of a big profile are and may
            // join them with nested loops. Each one is analyzed before it is read.
            $this->connection->executeStatement('ANALYZE demo_stock_line');
            $this->connection->executeStatement(
                'INSERT INTO inventory_reservation_line (reservation_key, variant_id, quantity) SELECT reference, variant_id, quantity FROM demo_stock_line',
            );

            // The movements of the reservations, with their ids and the running sums by variant (computed once).
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_event AS
                 SELECT x.*, sum(x.physical_delta) OVER w AS physical_running, sum(x.reserved_delta) OVER w AS reserved_running
                 FROM (
                     SELECT e.*, '.Sql::uuidV7('e.occurred_at', 'k.h')." AS id
                     FROM (
                         SELECT variant_id, placed_at AS occurred_at, 'reservation' AS type, 0 AS physical_delta, quantity AS reserved_delta, reference,
                                CAST(NULL AS text) AS actor_id, CAST(NULL AS text) AS actor_name, CAST(NULL AS text) AS note
                         FROM demo_stock_line
                         UNION ALL
                         SELECT variant_id, shipped_at, 'commit', -quantity, -quantity, reference, NULL, NULL, NULL FROM demo_stock_line WHERE shipped_at IS NOT NULL
                         UNION ALL
                         SELECT variant_id, cancelled_at, 'release', 0, -quantity, reference, NULL, NULL, NULL FROM demo_stock_line WHERE cancelled_at IS NOT NULL
                         UNION ALL
                         -- The restocks of the returns of the orders of the window (CommandBusReturnedStock: a receipt by the staff member per variant fit for sale).
                         SELECT CAST(x.e->>'variantId' AS uuid), r.restocked_at, 'receipt', CAST(x.e->>'quantity' AS int), 0,
                                'return:' || r.id::text || ':' || (x.e->>'variantId'), r.restocked_by_staff_id, r.restocked_by_username,
                                'Zwrot ' || r.sequence || ' zamówienia ' || o.number
                         FROM ordering_order o JOIN ordering_order_return r ON r.order_id = o.id
                         CROSS JOIN LATERAL jsonb_array_elements(r.restock_lines) AS x(e)
                         WHERE o.placed_at > CAST(:start AS timestamptz) AND ".self::GENERATED." AND CAST(x.e->>'quantity' AS int) > 0
                     ) e
                     CROSS JOIN LATERAL (SELECT md5(CAST(:seed AS text) || ':' || e.type || ':' || e.reference || ':' || e.variant_id::text) AS h) k
                 ) x
                 WINDOW w AS (PARTITION BY x.variant_id ORDER BY x.occurred_at, x.id ROWS UNBOUNDED PRECEDING)",
                $parameters,
            );
            $this->connection->executeStatement('ANALYZE demo_stock_event');
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_variant AS
                 SELECT v.id AS variant_id, v.product_id, coalesce(t.peak, 0) AS peak, coalesce(t.committed, 0) AS committed, coalesce(t.restocked, 0) AS restocked,
                        coalesce(t.reserved, 0) AS reserved, coalesce(t.movements, 0) AS movements, t.last_at,
                        CASE WHEN h.hash % 100 < '.self::EMPTY_PERCENT.' THEN 0
                             ELSE 1 + (h.hash / 100) % 40 + CASE WHEN (h.hash / 4000) % 5 = 0 THEN (h.hash / 20000) % 300 ELSE 0 END END AS drawn
                 FROM catalog_product_variant v
                 CROSS JOIN LATERAL (SELECT CAST(CAST(\'x\' || substr(md5(:seed || \':stock:\' || v.id::text), 1, 7) AS bit(28)) AS int) AS hash) h
                 LEFT JOIN (
                     SELECT variant_id, max(reserved_running) AS peak, -sum(physical_delta) FILTER (WHERE type <> \'receipt\') AS committed, sum(physical_delta) FILTER (WHERE type = \'receipt\') AS restocked,
                            sum(reserved_delta) AS reserved, count(*) AS movements, max(occurred_at) AS last_at
                     FROM demo_stock_event GROUP BY variant_id
                 ) t ON t.variant_id = v.id
                 WHERE NOT EXISTS (SELECT 1 FROM inventory_stock_item s WHERE s.variant_id = v.id)',
                $parameters,
            );

            $this->connection->executeStatement('ANALYZE demo_stock_variant');

            // The warehouses of each variant with units: 1, 2 or 3 of the 100, a step apart, and the share of each; the
            // first by priority (the lowest number) holds the rest of the stock and opens with what the window committed
            // less what came back into it (a return restocks no more than its order committed).
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_place AS
                 SELECT p.variant_id, p.n, p.first, p.share, p.share + CASE WHEN p.first THEN p.committed - p.restocked ELSE 0 END AS opening,
                        '.\sprintf(self::WAREHOUSE_ID, 'p.n').' AS warehouse_id,
                        \'opening:\' || p.variant_id::text || CASE WHEN p.first THEN \'\' ELSE \':MAG-\' || lpad(CAST(p.n AS text), 3, \'0\') END AS reference
                 FROM (
                     SELECT s.variant_id, s.committed, s.restocked, s.n, s.n = min(s.n) OVER (PARTITION BY s.variant_id) AS first,
                            CASE WHEN s.n = min(s.n) OVER (PARTITION BY s.variant_id) THEN s.stock - (s.k - 1) * (s.stock / s.k) ELSE s.stock / s.k END AS share
                     FROM (
                         SELECT v.variant_id, v.committed, v.restocked, greatest(v.peak, v.drawn) + v.restocked AS stock, w.k, 1 + (w.a + j.j * w.d) % 100 AS n
                         FROM demo_stock_variant v
                         CROSS JOIN LATERAL (SELECT CAST(CAST(\'x\' || substr(md5(:seed || \':warehouses:\' || v.variant_id::text), 1, 7) AS bit(28)) AS int) AS hash) h
                         CROSS JOIN LATERAL (SELECT CASE WHEN h.hash % 10 < 6 THEN 1 WHEN h.hash % 10 < 9 THEN 2 ELSE 3 END AS k, (h.hash / 10) % 100 AS a, 1 + (h.hash / 1000) % 33 AS d) w
                         CROSS JOIN LATERAL generate_series(0, w.k - 1) AS j(j)
                         WHERE (v.movements > 0 OR v.drawn > 0) AND greatest(v.peak, v.drawn) + v.restocked > 0
                     ) s
                 ) p',
                $parameters,
            );

            $this->connection->executeStatement('ANALYZE demo_stock_place');

            // The opening receipts, one in each warehouse of a variant: together the stock at the end and what the window
            // committed, with the running sum of the variant in the order of their ids.
            $openings = (int) $this->connection->executeStatement(
                "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, warehouse_id, occurred_at)
                 SELECT o.id, o.variant_id, 'receipt', o.opening, 0, sum(o.opening) OVER (PARTITION BY o.variant_id ORDER BY o.id), 0, NULL, NULL, o.reference, 'seed', NULL, NULL, o.warehouse_id, CAST(:start AS timestamptz)
                 FROM (
                     SELECT p.*, ".Sql::uuidV7('CAST(:start AS timestamptz)', 'k.h')." AS id
                     FROM demo_stock_place p
                     CROSS JOIN LATERAL (SELECT md5(CAST(:seed AS text) || ':receipt:' || p.reference) AS h) k
                     WHERE p.opening > 0
                 ) o",
                $parameters,
            );
            $movements = (int) $this->connection->executeStatement(
                "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, warehouse_id, occurred_at)
                 SELECT e.id, e.variant_id, e.type, e.physical_delta, e.reserved_delta,
                        greatest(v.peak, v.drawn) + v.committed + e.physical_running, e.reserved_running,
                        NULL, e.note, e.reference, CASE WHEN e.type = 'receipt' THEN 'staff' ELSE 'system' END, e.actor_id, e.actor_name,
                        CASE WHEN e.type IN ('commit', 'receipt') THEN p.warehouse_id END, e.occurred_at
                 FROM demo_stock_event e JOIN demo_stock_variant v ON v.variant_id = e.variant_id
                 LEFT JOIN demo_stock_place p ON p.variant_id = e.variant_id AND p.first",
                $parameters,
            );
            $items = (int) $this->connection->executeStatement(
                'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at)
                 SELECT variant_id, product_id, CASE WHEN movements > 0 OR drawn > 0 THEN greatest(peak, drawn) + restocked ELSE 0 END, reserved,
                        CASE WHEN movements > 0 OR drawn > 0 THEN movements + 1 ELSE 0 END, coalesce(last_at, CAST(:start AS timestamptz))
                 FROM demo_stock_variant',
                $parameters,
            );
            $this->connection->executeStatement(
                'INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) SELECT variant_id, warehouse_id, share FROM demo_stock_place WHERE share > 0',
            );
            [$transfers, $transferMovements] = $this->loadTransfers($parameters);
            $this->connection->executeStatement('DROP TABLE demo_stock_line, demo_stock_event, demo_stock_variant, demo_stock_place');

            return ['reservations' => $reservations, 'movements' => $openings + $movements + $transferMovements, 'items' => $items, 'transfers' => $transfers];
        });
    }

    /**
     * The transfers of the variants of this run (see the class), inside the transaction of load().
     *
     * @param array{orders: int, start: string, seed: string} $parameters
     *
     * @return array{int, int} the transfers and their movements
     */
    private function loadTransfers(array $parameters): array
    {
        $h = static fn (string $hash, int $at): string => \sprintf(self::HASH_INT, $hash, $at);
        $parameters = ['start' => $parameters['start'], 'seed' => $parameters['seed']];
        $this->connection->executeStatement('DROP TABLE IF EXISTS demo_transfer_pool, demo_transfer, demo_transfer_line, demo_transfer_moved, demo_transfer_running');
        // The statistics of the tables load() has just filled in this transaction, before the reads below join them. The
        // ones in pg_class may count none of these rows: a vacuum of another session (autovacuum) does not count the rows
        // of a transaction in progress and sets reltuples to 0 while their pages are there. The planner then expects one
        // row and may loop over the whole table for each row of the other side (the insert of the new warehouse rows: over
        // a minute instead of a fraction of a second at 200 000 variants, StockTransfersPoolScaleTest). ANALYZE counts the
        // rows of its own transaction and keeps such a vacuum off the tables until the commit.
        $this->connection->executeStatement('ANALYZE inventory_stock_movement, inventory_warehouse_stock, inventory_stock_item');
        // Each variant of the run with units in one of its warehouses, with the units its lines may move together.
        $this->connection->executeStatement(
            "CREATE TEMP TABLE demo_transfer_pool AS
             SELECT p.variant_id, p.n, least(p.share, a.least_available) AS budget,
                    row_number() OVER (PARTITION BY p.n ORDER BY md5(:seed || ':transfer-pool:' || p.variant_id::text)) - 1 AS pos,
                    count(*) OVER (PARTITION BY p.n) AS size
             FROM (
                 SELECT DISTINCT ON (variant_id) variant_id, n, share FROM demo_stock_place WHERE share > 0
                 ORDER BY variant_id, md5(:seed || ':transfer-source:' || variant_id::text || ':' || n)
             ) p
             JOIN (
                 SELECT m.variant_id, min(m.physical_after - m.reserved_after) AS least_available
                 FROM inventory_stock_movement m JOIN demo_stock_variant v ON v.variant_id = m.variant_id GROUP BY m.variant_id
             ) a ON a.variant_id = p.variant_id
             WHERE least(p.share, a.least_available) > 0",
            $parameters,
        );
        $this->connection->executeStatement('ANALYZE demo_transfer_pool');
        // The transfers: a source among the warehouses of the pool, another warehouse as the destination, the status and
        // the moments of the transitions. The size of the pool of a warehouse is read once per warehouse (`sizes`), not
        // scanned from the pool for each of the candidates.
        $this->connection->executeStatement(
            'CREATE TEMP TABLE demo_transfer AS
             WITH sizes AS (SELECT n, max(size) AS size FROM demo_transfer_pool GROUP BY n)
             SELECT x.*, '.Sql::uuidV7('x.created_at', 'x.h')." AS id,
                    CASE WHEN x.bucket < 70 THEN 'received' WHEN x.bucket < 80 THEN 'in_transit' WHEN x.bucket < 90 THEN 'created' ELSE 'cancelled' END AS status,
                    x.bucket < 80 OR x.bucket >= 95 AS dispatched
             FROM (
                 SELECT t.t, k.h, w.n, 1 + (w.n + ".$h('k.h', 1).' % 99) % 100 AS destination, k.bucket,
                        s.size, least(1 + '.$h('k.h', 9).' % 20, s.size) AS lines, '.$h('k.h', 17).' % s.size AS first,
                        CAST(:start AS timestamptz) + make_interval(secs => '.$h('k.h', 25).' % ('.self::TRANSFER_DAYS.' * 86400)) AS created_at,
                        make_interval(secs => 3600 + '.$h('k.h', 2).' % (47 * 3600)) AS to_dispatch,
                        make_interval(secs => 7200 + '.$h('k.h', 10).' % (70 * 3600)) AS to_end
                 FROM generate_series(0, '.(self::TRANSFERS + self::TRANSFERS / 5 - 1).") AS t(t)
                 CROSS JOIN LATERAL (SELECT md5(:seed || ':transfer:' || t.t) AS h) k0
                 CROSS JOIN LATERAL (SELECT k0.h, ".$h('k0.h', 18).' % 100 AS bucket) k
                 CROSS JOIN (SELECT array_agg(n ORDER BY n) AS sources FROM sizes) a
                 CROSS JOIN LATERAL (SELECT a.sources[1 + '.$h('k.h', 3).' % cardinality(a.sources)] AS n) w
                 JOIN sizes s ON s.n = w.n
                 WHERE cardinality(a.sources) > 0
             ) x',
            $parameters,
        );
        $this->connection->executeStatement('ANALYZE demo_transfer');
        // The lines: consecutive variants of the pool of the source, then only as long as the lines of a variant stay
        // within its units, in the order of the transfers. The position wraps at the size the transfer carries, not at the
        // one of the pool row: only then both parts of the join key come from the transfer and the pool is read once, not
        // once per line of the same warehouse (a join on `n` alone with the position as a filter).
        $this->connection->executeStatement(
            'CREATE TEMP TABLE demo_transfer_line AS
             SELECT l.transfer_id, l.variant_id, l.quantity
             FROM (
                 SELECT t.id AS transfer_id, p.variant_id, p.budget, 1 + '.$h("md5(:seed || ':transfer-line:' || t.t || ':' || i.i)", 1).' % 3 AS quantity,
                        sum(1 + '.$h("md5(:seed || ':transfer-line:' || t.t || ':' || i.i)", 1).' % 3) OVER (PARTITION BY p.variant_id ORDER BY t.created_at, t.id) AS moved
                 FROM demo_transfer t
                 CROSS JOIN LATERAL generate_series(0, t.lines - 1) AS i(i)
                 JOIN demo_transfer_pool p ON p.n = t.n AND p.pos = (t.first + i.i) % t.size
             ) l
             WHERE l.moved <= l.budget',
            $parameters,
        );
        $this->connection->executeStatement('ANALYZE demo_transfer_line');
        // A fifth more candidates than needed: a transfer whose variants have no units left gets no line; of the
        // others the first ones stay. Dropping a later candidate only gives units back, so the kept lines stay within.
        $this->connection->executeStatement(
            'DELETE FROM demo_transfer t WHERE NOT EXISTS (SELECT 1 FROM demo_transfer_line l WHERE l.transfer_id = t.id)
                OR t.t NOT IN (SELECT k.t FROM demo_transfer k WHERE EXISTS (SELECT 1 FROM demo_transfer_line l WHERE l.transfer_id = k.id) ORDER BY k.t LIMIT '.self::TRANSFERS.')',
        );
        $this->connection->executeStatement('DELETE FROM demo_transfer_line l WHERE NOT EXISTS (SELECT 1 FROM demo_transfer t WHERE t.id = l.transfer_id)');
        // The statistics of what is left, for the reads below.
        $this->connection->executeStatement('ANALYZE demo_transfer, demo_transfer_line');

        // The numbers follow the moments of the creation after the last number there is (none after the reset), not the
        // identity, whose next value depends on the runs before; the identity then goes past them.
        $transfers = (int) $this->connection->executeStatement(
            "INSERT INTO inventory_stock_transfer (id, number, idempotency_key, source_warehouse_id, destination_warehouse_id, status, note, line_count, total_quantity, version,
                                                   created_at, created_by, dispatched_at, dispatched_by, received_at, received_by, cancelled_at, cancelled_by)
             OVERRIDING SYSTEM VALUE
             SELECT t.id, (SELECT coalesce(max(number), 0) FROM inventory_stock_transfer) + row_number() OVER (ORDER BY t.created_at, t.id), 'demo:' || t.id::text, ".\sprintf(self::WAREHOUSE_ID, 't.n').', '.\sprintf(self::WAREHOUSE_ID, 't.destination').", t.status, NULL, q.lines, q.units,
                    1 + CASE WHEN t.dispatched THEN 1 ELSE 0 END + CASE WHEN t.status IN ('received', 'cancelled') THEN 1 ELSE 0 END,
                    t.created_at, NULL, CASE WHEN t.dispatched THEN t.created_at + t.to_dispatch END, NULL,
                    CASE WHEN t.status = 'received' THEN t.created_at + t.to_dispatch + t.to_end END, NULL,
                    CASE WHEN t.status = 'cancelled' THEN t.created_at + CASE WHEN t.dispatched THEN t.to_dispatch + t.to_end ELSE t.to_dispatch END END, NULL
             FROM demo_transfer t
             JOIN (SELECT transfer_id, count(*) AS lines, sum(quantity) AS units FROM demo_transfer_line GROUP BY transfer_id) q ON q.transfer_id = t.id
             ORDER BY t.created_at, t.id",
        );
        // The movements below join the transfers just inserted.
        $this->connection->executeStatement('ANALYZE inventory_stock_transfer');
        $this->connection->executeStatement(
            "SELECT setval(pg_get_serial_sequence('inventory_stock_transfer', 'number'), max(number)) FROM inventory_stock_transfer HAVING count(*) > 0",
        );
        $this->connection->executeStatement(
            "INSERT INTO inventory_stock_transfer_line (transfer_id, variant_id, quantity, sku, product_id, product_name, variant_label)
             SELECT l.transfer_id, l.variant_id, l.quantity, coalesce(v.sku, ''), v.product_id, p.name,
                    coalesce((SELECT string_agg(o.value, ', ' ORDER BY o.position) FROM jsonb_array_elements_text(v.option_values) WITH ORDINALITY AS o(value, position)), '')
             FROM demo_transfer_line l JOIN catalog_product_variant v ON v.id = l.variant_id JOIN catalog_product p ON p.id = v.product_id",
        );

        // The movements of the dispatched transfers, then the warehouses, the records and the values after each movement.
        $movements = (int) $this->connection->executeStatement(
            'INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, warehouse_id, occurred_at)
             SELECT '.Sql::uuidV7('e.occurred_at', "md5(CAST(:seed AS text) || ':' || e.type || ':' || e.reference || ':' || e.variant_id::text)").", e.variant_id, e.type, e.delta, 0, 0, 0, NULL, NULL, e.reference, 'seed', NULL, NULL, e.warehouse_id, e.occurred_at
             FROM (
                 SELECT l.variant_id, 'transfer_out' AS type, -l.quantity AS delta, s.source_warehouse_id AS warehouse_id, s.dispatched_at AS occurred_at, r.reference
                 FROM inventory_stock_transfer s JOIN demo_transfer_line l ON l.transfer_id = s.id
                 CROSS JOIN LATERAL (SELECT 'MM-' || lpad(CAST(s.number AS text), greatest(6, length(CAST(s.number AS text))), '0') AS reference) r
                 WHERE s.dispatched_at IS NOT NULL
                 UNION ALL
                 SELECT l.variant_id, 'transfer_in', l.quantity, CASE WHEN s.status = 'received' THEN s.destination_warehouse_id ELSE s.source_warehouse_id END,
                        coalesce(s.received_at, s.cancelled_at), r.reference
                 FROM inventory_stock_transfer s JOIN demo_transfer_line l ON l.transfer_id = s.id
                 CROSS JOIN LATERAL (SELECT 'MM-' || lpad(CAST(s.number AS text), greatest(6, length(CAST(s.number AS text))), '0') AS reference) r
                 WHERE s.dispatched_at IS NOT NULL AND s.status IN ('received', 'cancelled')
             ) e",
            $parameters,
        );
        // Statistics of the movements as they are now, with the ones of the transfers, for every read of them below: the
        // transfer types are not in the statistics taken before them, and from an empty table the planner loops over the
        // movements for every row.
        $this->connection->executeStatement('ANALYZE inventory_stock_movement');
        $this->connection->executeStatement(
            "CREATE TEMP TABLE demo_transfer_moved AS
             SELECT m.variant_id, m.warehouse_id, sum(m.physical_delta) AS delta, count(*) AS movements, max(m.occurred_at) AS last_at
             FROM inventory_stock_movement m
             WHERE m.type IN ('transfer_out', 'transfer_in') AND m.variant_id IN (SELECT variant_id FROM demo_transfer_line)
             GROUP BY m.variant_id, m.warehouse_id",
        );
        $this->connection->executeStatement('ANALYZE demo_transfer_moved');
        // An update first: the check of the table refuses a negative row even when the insert would become an update.
        $this->connection->executeStatement(
            'UPDATE inventory_warehouse_stock w SET physical = w.physical + d.delta FROM demo_transfer_moved d WHERE w.variant_id = d.variant_id AND w.warehouse_id = d.warehouse_id',
        );
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) SELECT d.variant_id, d.warehouse_id, d.delta FROM demo_transfer_moved d
             WHERE d.delta <> 0 AND NOT EXISTS (SELECT 1 FROM inventory_warehouse_stock w WHERE w.variant_id = d.variant_id AND w.warehouse_id = d.warehouse_id)',
        );
        $this->connection->executeStatement('DELETE FROM inventory_warehouse_stock w USING (SELECT DISTINCT variant_id FROM demo_transfer_moved) d WHERE w.variant_id = d.variant_id AND w.physical = 0');
        $this->connection->executeStatement(
            'UPDATE inventory_stock_item s SET physical = s.physical + d.delta, version = s.version + d.movements, updated_at = greatest(s.updated_at, d.last_at)
             FROM (SELECT variant_id, sum(delta) AS delta, sum(movements) AS movements, max(last_at) AS last_at FROM demo_transfer_moved GROUP BY variant_id) d
             WHERE s.variant_id = d.variant_id',
        );
        // The running sums in a table of their own with statistics, so the update joins it by the key of the movement.
        $this->connection->executeStatement(
            'CREATE TEMP TABLE demo_transfer_running AS
             SELECT x.id, sum(x.physical_delta) OVER w AS physical, sum(x.reserved_delta) OVER w AS reserved, x.physical_after, x.reserved_after
             FROM inventory_stock_movement x JOIN (SELECT DISTINCT variant_id FROM demo_transfer_moved) v ON v.variant_id = x.variant_id
             WINDOW w AS (PARTITION BY x.variant_id ORDER BY x.occurred_at, x.id ROWS UNBOUNDED PRECEDING)',
        );
        $this->connection->executeStatement('DELETE FROM demo_transfer_running WHERE (physical_after, reserved_after) = (physical, reserved)');
        $this->connection->executeStatement('ANALYZE demo_transfer_running');
        $this->connection->executeStatement(
            'UPDATE inventory_stock_movement m SET physical_after = r.physical, reserved_after = r.reserved FROM demo_transfer_running r WHERE m.id = r.id',
        );
        $this->connection->executeStatement('DROP TABLE demo_transfer_pool, demo_transfer, demo_transfer_line, demo_transfer_moved, demo_transfer_running');

        return [$transfers, $movements];
    }

    /**
     * Step 7: the sequence of the numbers past the whole range of the generator (the numbers of its orders are the first
     * number plus the index of the order, below the orders of the profile), never back, so a number is never given twice:
     * an order the shop takes during or after the generation never gets a number of the generator.
     *
     * @return int the last value of the sequence
     */
    public function advanceOrderNumbers(RunContext $context): int
    {
        return Sql::int($this->connection->fetchOne(
            "SELECT setval('ordering_order_number_seq', greatest((SELECT last_value FROM ordering_order_number_seq), CAST(? AS bigint)), true)",
            [OrderNumber::FIRST + $context->profile->orders],
        ));
    }
}
