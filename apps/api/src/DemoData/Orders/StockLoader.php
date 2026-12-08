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
 * Ids of movements are UUID v7 of their moment with bits from md5 of the seed, the kind, the reference and the variant.
 *
 * Tables written: inventory_warehouse, inventory_reservation, inventory_reservation_line, inventory_stock_movement,
 * inventory_stock_item, inventory_warehouse_stock.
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
    /** An order of the generator (alias `o`): its number index, the number less the first number, is from 0 to below the orders of the profile. */
    private const string GENERATED = '(CAST(substr(o.number, 3) AS bigint) - '.OrderNumber::FIRST.' >= 0 AND CAST(substr(o.number, 3) AS bigint) - '.OrderNumber::FIRST.' < :orders)';

    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
    ) {
    }

    /**
     * @return array{reservations: int, movements: int, items: int}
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
            $this->connection->executeStatement(
                'INSERT INTO inventory_reservation_line (reservation_key, variant_id, quantity) SELECT reference, variant_id, quantity FROM demo_stock_line',
            );

            // The movements of the reservations, with their ids and the running sums by variant (computed once).
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_event AS
                 SELECT x.*, sum(x.physical_delta) OVER w AS physical_running, sum(x.reserved_delta) OVER w AS reserved_running
                 FROM (
                     SELECT e.*, '.self::uuidV7('e.occurred_at', 'k.h')." AS id
                     FROM (
                         SELECT variant_id, placed_at AS occurred_at, 'reservation' AS type, 0 AS physical_delta, quantity AS reserved_delta, reference FROM demo_stock_line
                         UNION ALL
                         SELECT variant_id, shipped_at, 'commit', -quantity, -quantity, reference FROM demo_stock_line WHERE shipped_at IS NOT NULL
                         UNION ALL
                         SELECT variant_id, cancelled_at, 'release', 0, -quantity, reference FROM demo_stock_line WHERE cancelled_at IS NOT NULL
                     ) e
                     CROSS JOIN LATERAL (SELECT md5(CAST(:seed AS text) || ':' || e.type || ':' || e.reference || ':' || e.variant_id::text) AS h) k
                 ) x
                 WINDOW w AS (PARTITION BY x.variant_id ORDER BY x.occurred_at, x.id ROWS UNBOUNDED PRECEDING)",
                $parameters,
            );
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_variant AS
                 SELECT v.id AS variant_id, v.product_id, coalesce(t.peak, 0) AS peak, coalesce(t.committed, 0) AS committed,
                        coalesce(t.reserved, 0) AS reserved, coalesce(t.movements, 0) AS movements, t.last_at,
                        CASE WHEN h.hash % 100 < '.self::EMPTY_PERCENT.' THEN 0
                             ELSE 1 + (h.hash / 100) % 40 + CASE WHEN (h.hash / 4000) % 5 = 0 THEN (h.hash / 20000) % 300 ELSE 0 END END AS drawn
                 FROM catalog_product_variant v
                 CROSS JOIN LATERAL (SELECT CAST(CAST(\'x\' || substr(md5(:seed || \':stock:\' || v.id::text), 1, 7) AS bit(28)) AS int) AS hash) h
                 LEFT JOIN (
                     SELECT variant_id, max(reserved_running) AS peak, -sum(physical_delta) AS committed, sum(reserved_delta) AS reserved, count(*) AS movements, max(occurred_at) AS last_at
                     FROM demo_stock_event GROUP BY variant_id
                 ) t ON t.variant_id = v.id
                 WHERE NOT EXISTS (SELECT 1 FROM inventory_stock_item s WHERE s.variant_id = v.id)',
                $parameters,
            );

            // The warehouses of each variant with units: 1, 2 or 3 of the 100, a step apart, and the share of each; the
            // first by priority (the lowest number) holds the rest of the stock and opens with what the window committed.
            $this->connection->executeStatement(
                'CREATE TEMP TABLE demo_stock_place AS
                 SELECT p.variant_id, p.n, p.first, p.share, p.share + CASE WHEN p.first THEN p.committed ELSE 0 END AS opening,
                        '.\sprintf(self::WAREHOUSE_ID, 'p.n').' AS warehouse_id,
                        \'opening:\' || p.variant_id::text || CASE WHEN p.first THEN \'\' ELSE \':MAG-\' || lpad(CAST(p.n AS text), 3, \'0\') END AS reference
                 FROM (
                     SELECT s.variant_id, s.committed, s.n, s.n = min(s.n) OVER (PARTITION BY s.variant_id) AS first,
                            CASE WHEN s.n = min(s.n) OVER (PARTITION BY s.variant_id) THEN s.stock - (s.k - 1) * (s.stock / s.k) ELSE s.stock / s.k END AS share
                     FROM (
                         SELECT v.variant_id, v.committed, greatest(v.peak, v.drawn) AS stock, w.k, 1 + (w.a + j.j * w.d) % 100 AS n
                         FROM demo_stock_variant v
                         CROSS JOIN LATERAL (SELECT CAST(CAST(\'x\' || substr(md5(:seed || \':warehouses:\' || v.variant_id::text), 1, 7) AS bit(28)) AS int) AS hash) h
                         CROSS JOIN LATERAL (SELECT CASE WHEN h.hash % 10 < 6 THEN 1 WHEN h.hash % 10 < 9 THEN 2 ELSE 3 END AS k, (h.hash / 10) % 100 AS a, 1 + (h.hash / 1000) % 33 AS d) w
                         CROSS JOIN LATERAL generate_series(0, w.k - 1) AS j(j)
                         WHERE (v.movements > 0 OR v.drawn > 0) AND greatest(v.peak, v.drawn) > 0
                     ) s
                 ) p',
                $parameters,
            );

            // The opening receipts, one in each warehouse of a variant: together the stock at the end and what the window
            // committed, with the running sum of the variant in the order of their ids.
            $openings = (int) $this->connection->executeStatement(
                "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, warehouse_id, occurred_at)
                 SELECT o.id, o.variant_id, 'receipt', o.opening, 0, sum(o.opening) OVER (PARTITION BY o.variant_id ORDER BY o.id), 0, NULL, NULL, o.reference, 'seed', NULL, NULL, o.warehouse_id, CAST(:start AS timestamptz)
                 FROM (
                     SELECT p.*, ".self::uuidV7('CAST(:start AS timestamptz)', 'k.h')." AS id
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
                        NULL, NULL, e.reference, 'system', NULL, NULL, CASE WHEN e.type = 'commit' THEN p.warehouse_id END, e.occurred_at
                 FROM demo_stock_event e JOIN demo_stock_variant v ON v.variant_id = e.variant_id
                 LEFT JOIN demo_stock_place p ON p.variant_id = e.variant_id AND p.first",
                $parameters,
            );
            $items = (int) $this->connection->executeStatement(
                'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at)
                 SELECT variant_id, product_id, CASE WHEN movements > 0 OR drawn > 0 THEN greatest(peak, drawn) ELSE 0 END, reserved,
                        CASE WHEN movements > 0 OR drawn > 0 THEN movements + 1 ELSE 0 END, coalesce(last_at, CAST(:start AS timestamptz))
                 FROM demo_stock_variant',
                $parameters,
            );
            $this->connection->executeStatement(
                'INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) SELECT variant_id, warehouse_id, share FROM demo_stock_place WHERE share > 0',
            );
            $this->connection->executeStatement('DROP TABLE demo_stock_line, demo_stock_event, demo_stock_variant, demo_stock_place');

            return ['reservations' => $reservations, 'movements' => $openings + $movements, 'items' => $items];
        });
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

    /**
     * A UUID v7 in SQL: the milliseconds of the moment and 74 bits of the 32 hexadecimal digits of the hash.
     */
    private static function uuidV7(string $moment, string $hash): string
    {
        return \sprintf(
            "CAST(lpad(to_hex(CAST(floor(extract(epoch FROM %1\$s) * 1000) AS bigint)), 12, '0') || '7' || substr(%2\$s, 1, 3) || substr('89ab', get_byte(decode(substr(%2\$s, 4, 2), 'hex'), 0) %% 4 + 1, 1) || substr(%2\$s, 6, 3) || substr(%2\$s, 9, 12) AS uuid)",
            $moment,
            $hash,
        );
    }
}
