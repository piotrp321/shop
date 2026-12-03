<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Accounts\AccountGenerator;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use App\Ordering\Domain\OrderNumber;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\PromotionalPrice;
use Doctrine\DBAL\Connection;

/**
 * The order and stock checks of demo-data:verify (steps 5 to 7, spec "Spójność"): the number of orders of the profile;
 * every generated variant has a stock record, its reserved stock is the sum of its active reservations and its last
 * movement is its stock; a paid order has an active reservation and a succeeded payment of its total; the lines of an
 * order less its discount and with its delivery are its total, and their sums with the delivery are its totals; an order with a code has its usage; an order of
 * a customer is of a generated account; the history of an order ends with its status; the unit price of a line is the
 * effective price of its variant at the placement (the last history entry then, lowered by the promotion running then
 * by the rule of Pricing) with the copy of that promotion. The line prices are checked for every order in the small
 * profiles and for one order in `orders / 100000` (by the index of the order) in the larger ones; every other check is
 * complete. Returns the violations; none means the orders and the stock are consistent.
 *
 * The orders of the load scenario (W13 of docs/features/performance-program/plan.md: guest orders of load/lib/flows.js with an
 * address `load-…@example.com`) are part of the data after a measurement. With `$loadOrders` they are left out of the
 * count of the profile and every one of them has the prices of its lines checked; every other check covers them as any
 * order.
 */
final readonly class OrdersVerifier
{
    private const int ORDERS_PER_PRICED_ORDER = 100_000;
    // An order of the load scenario: a guest with the address of load/lib/flows.js (the generator's guests have person names).
    private const string LOAD_ORDER = "o.owner_type = 'guest' AND o.email LIKE 'load-%@example.com'";

    public function __construct(
        private Connection $connection,
        private PersonDictionaries $people,
        private SeedCatalog $seed,
    ) {
    }

    /**
     * One order in this many has the prices of its lines checked: all of them up to 100000 orders.
     */
    public static function priceSample(int $orders): int
    {
        return max(1, intdiv($orders, self::ORDERS_PER_PRICED_ORDER));
    }

    /**
     * @return list<string>
     */
    public function violations(RunContext $context, bool $loadOrders = false, ?string $since = null): array
    {
        $seedSlugs = Sql::textArray(array_keys($this->seed->products()));
        $scoped = null !== $since;
        if ($scoped) {
            $this->scope($since);
        }
        // The orders and the stock records to check: all of them, or those of the scope (changed since the given moment).
        $orders = $scoped ? '(SELECT x.* FROM demo_verify_order c JOIN ordering_order x ON x.id = c.order_id)' : 'ordering_order';
        $items = $scoped ? '(SELECT x.* FROM demo_verify_variant c JOIN inventory_stock_item x ON x.variant_id = c.variant_id)' : 'inventory_stock_item';
        $lines = $scoped ? '(SELECT x.* FROM demo_verify_order c JOIN ordering_order_line x ON x.order_id = c.order_id)' : 'ordering_order_line';
        $reserving = $scoped ? ' AND l.variant_id IN (SELECT variant_id FROM demo_verify_variant)' : '';
        // The last movement of every variant in one pass (a sort of the movements, not a lookup per variant); of the variants of the scope, a lookup each.
        $last = $scoped
            ? 'SELECT s.variant_id, count(*) OVER () FROM '.$items.' s JOIN LATERAL (SELECT m.physical_after, m.reserved_after FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id ORDER BY m.occurred_at DESC, m.id DESC LIMIT 1) l ON true'
            : 'SELECT s.variant_id, count(*) OVER () FROM inventory_stock_item s JOIN (SELECT DISTINCT ON (variant_id) variant_id, physical_after, reserved_after FROM inventory_stock_movement ORDER BY variant_id, occurred_at DESC, id DESC) l ON l.variant_id = s.variant_id';

        return [
            ...$this->orderCount($context, $loadOrders),
            ...($scoped ? [] : $this->variantsWithoutStock($seedSlugs)),
            ...$this->listed('The reserved stock of a variant is not the sum of its active reservations (variants)',
                "SELECT s.variant_id, count(*) OVER () FROM $items s
                 LEFT JOIN (SELECT l.variant_id, sum(l.quantity) AS quantity FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE r.status = 'active'$reserving GROUP BY l.variant_id) a ON a.variant_id = s.variant_id
                 WHERE s.reserved <> coalesce(a.quantity, 0) ORDER BY s.variant_id"),
            ...$this->listed('The last movement of a variant is not its stock (variants)',
                $last.' WHERE (l.physical_after, l.reserved_after) IS DISTINCT FROM (s.physical, s.reserved) ORDER BY s.variant_id'),
            ...$this->listed('A paid order has no active reservation',
                "SELECT o.number, count(*) OVER () FROM $orders o WHERE o.status = 'paid' AND NOT EXISTS (SELECT 1 FROM inventory_reservation r WHERE r.reservation_key = o.id::text AND r.status = 'active') ORDER BY o.number"),
            // The totals of an order are its lines with its delivery (0 for the generated orders, without a method).
            ...$this->listed('The lines of an order less its discount and with its delivery are not its total',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o JOIN (SELECT order_id, sum(unit_gross * quantity) AS value, sum(discount_gross) AS discount, sum(line_net) AS net, sum(line_vat) AS vat, sum(line_gross) AS gross FROM '.$lines.' GROUP BY order_id) l ON l.order_id = o.id
                 WHERE l.value - coalesce(o.discount_gross, 0) + o.delivery_gross <> o.total_gross OR l.discount <> coalesce(o.discount_gross, 0)
                    OR (l.net + o.delivery_net, l.vat + o.delivery_vat, l.gross + o.delivery_gross) IS DISTINCT FROM (o.total_net, o.total_vat, o.total_gross) ORDER BY o.number'),
            ...$this->listed('A paid order has no succeeded payment of its total',
                "SELECT o.number, count(*) OVER () FROM $orders o WHERE o.paid_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payment_payment p WHERE p.id = o.payment_id AND p.order_id = o.id AND p.status = 'succeeded' AND p.amount = o.total_gross) ORDER BY o.number"),
            ...$this->listed('An order with a discount code has no usage of the code',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o WHERE o.discount_code IS NOT NULL AND NOT EXISTS (SELECT 1 FROM pricing_discount_code_usage u JOIN pricing_discount_code c ON c.id = u.code_id WHERE u.order_id = o.id AND c.code = o.discount_code) ORDER BY o.number'),
            ...$this->listed('The history of an order does not end with its status',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o LEFT JOIN LATERAL (SELECT h.to_status FROM ordering_order_status_change h WHERE h.order_id = o.id ORDER BY h.position DESC LIMIT 1) l ON true
                 WHERE l.to_status IS DISTINCT FROM o.status ORDER BY o.number'),
            ...$this->foreignCustomers($context, $orders),
            ...$this->linePrices($scoped ? 1 : self::priceSample($context->profile->orders), $loadOrders, $orders),
        ];
    }

    /**
     * The orders of the load scenario by status.
     *
     * @return array<string, int>
     */
    public function loadOrderStatuses(): array
    {
        $counts = [];
        foreach ($this->connection->iterateNumeric('SELECT o.status, count(*) FROM ordering_order o WHERE '.self::LOAD_ORDER.' GROUP BY o.status ORDER BY o.status') as [$status, $count]) {
            $counts[Sql::string($status)] = Sql::int($count);
        }

        return $counts;
    }

    /**
     * The orders of the load scenario still new: neither paid nor expired yet.
     */
    public function newLoadOrders(): int
    {
        return Sql::int($this->connection->fetchOne('SELECT count(*) FROM ordering_order o WHERE o.status = \'new\' AND '.self::LOAD_ORDER));
    }

    /**
     * The count of the orders against the profile; when it differs, the orders that are neither of the generator (a number
     * past the last of the profile) nor of the load scenario, with what tells where they come from.
     *
     * @return list<string>
     */
    private function orderCount(RunContext $context, bool $loadOrders): array
    {
        $expected = $context->profile->orders;
        if (!$loadOrders) {
            $all = Sql::int($this->connection->fetchOne('SELECT count(*) FROM ordering_order'));

            return $all === $expected ? [] : [\sprintf('The profile %s has %d orders of the generator, the table has %d.', $context->profile->name, $expected, $all), ...$this->strangers($expected, false)];
        }
        $row = $this->connection->fetchNumeric('SELECT count(*) FILTER (WHERE NOT ('.self::LOAD_ORDER.')), count(*) FILTER (WHERE '.self::LOAD_ORDER.') FROM ordering_order o');
        [$count, $load] = false === $row ? [0, 0] : [Sql::int($row[0]), Sql::int($row[1])];

        return $count === $expected ? [] : [\sprintf('The profile %s has %d orders of the generator, the table has %d (without %d orders of the load scenario).', $context->profile->name, $expected, $count, $load), ...$this->strangers($expected, true)];
    }

    /**
     * The orders past the last number of the generator (the number is its index from the first one) that are not of the
     * load scenario (with $loadOrders): the number, the status, the owner, the minute of the placement and the domain of the
     * address only when it is one reserved for tests (example.com, .org, .net), else `other`: the output reaches the logs, and the
     * order may be a real customer's (never any part of the local part, never the exact second).
     *
     * @return list<string>
     */
    private function strangers(int $generated, bool $loadOrders): array
    {
        $rows = $this->connection->fetchAllNumeric(
            "SELECT o.number, o.status, o.owner_type, to_char(o.placed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI\"Z\"'), CASE WHEN lower(split_part(o.email, '@', 2)) IN ('example.com', 'example.org', 'example.net') THEN lower(split_part(o.email, '@', 2)) ELSE 'other' END, count(*) OVER ()
             FROM ordering_order o WHERE CAST(substr(o.number, 3) AS bigint) - ".OrderNumber::FIRST.' >= ?'.($loadOrders ? ' AND NOT ('.self::LOAD_ORDER.')' : '').'
             ORDER BY CAST(substr(o.number, 3) AS bigint) LIMIT '.(Listing::SHOWN + 1),
            [$generated],
        );

        return Listing::counted(
            $loadOrders ? 'An order is neither of the generator nor of the load scenario' : 'An order is not of the generator',
            array_map(static fn (array $row): string => \sprintf('%s (%s, %s, placed %s, %s)', Sql::string($row[0]), Sql::string($row[1]), Sql::string($row[2]), Sql::string($row[3]), Sql::string($row[4])), $rows),
            [] === $rows ? 0 : Sql::int($rows[0][5]),
        );
    }

    /**
     * The orders and the variants that changed since the given moment (less the margin of VerifiedState), in two
     * temporary tables: an order placed, a step of its history, one of its payments or a reservation of it; a variant with a
     * movement, a change of its stock record or a reservation of it.
     */
    private function scope(string $since): void
    {
        $from = "CAST(:since AS timestamptz) - interval '".VerifiedState::MARGIN."'";
        $uuid = "'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\$'";
        foreach (['demo_verify_order' => 'order_id', 'demo_verify_variant' => 'variant_id'] as $table => $column) {
            $this->connection->executeStatement(\sprintf('DROP TABLE IF EXISTS %s', $table));
            $this->connection->executeStatement(\sprintf('CREATE TEMP TABLE %s (%s uuid PRIMARY KEY)', $table, $column));
        }
        $this->connection->executeStatement(
            "INSERT INTO demo_verify_order SELECT id FROM ordering_order WHERE placed_at >= $from
             UNION SELECT id FROM ordering_order WHERE paid_at >= $from
             UNION SELECT order_id FROM ordering_order_status_change WHERE occurred_at >= $from
             UNION SELECT order_id FROM payment_payment WHERE created_at >= $from OR completed_at >= $from OR executed_at >= $from
             UNION SELECT o.id FROM inventory_reservation r JOIN ordering_order o ON o.id = CASE WHEN r.reservation_key ~ $uuid THEN CAST(r.reservation_key AS uuid) END WHERE r.updated_at >= $from",
            ['since' => $since],
        );
        $this->connection->executeStatement(
            "INSERT INTO demo_verify_variant SELECT variant_id FROM inventory_stock_movement WHERE occurred_at >= $from
             UNION SELECT variant_id FROM inventory_stock_item WHERE updated_at >= $from
             UNION SELECT l.variant_id FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE r.updated_at >= $from",
            ['since' => $since],
        );
        $this->connection->executeStatement('ANALYZE demo_verify_order');
        $this->connection->executeStatement('ANALYZE demo_verify_variant');
    }

    /**
     * @return list<string>
     */
    private function variantsWithoutStock(string $seedSlugs): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT d.slug, count(*) OVER () FROM (SELECT DISTINCT p.slug FROM catalog_product_variant v JOIN catalog_product p ON p.id = v.product_id
             WHERE NOT (p.slug = ANY(?::text[])) AND NOT EXISTS (SELECT 1 FROM inventory_stock_item s WHERE s.variant_id = v.id)) d ORDER BY d.slug LIMIT '.(Listing::SHOWN + 1),
            [$seedSlugs],
        );

        return Listing::counted('A variant has no stock record (products)', array_map(static fn (array $row): string => Sql::string($row[0]), $rows), [] === $rows ? 0 : Sql::int($rows[0][1]));
    }

    /**
     * @return list<string>
     */
    private function listed(string $what, string $query): array
    {
        // The count of every row before the limit: the line says how many there are in all.
        $items = [];
        $total = 0;
        foreach ($this->connection->fetchAllNumeric($query.' LIMIT '.(Listing::SHOWN + 1)) as $row) {
            $items[] = Sql::string($row[0]);
            $total = Sql::int($row[1]);
        }

        return Listing::counted($what, $items, $total);
    }

    /**
     * The customers of the orders against the ids of the generated accounts (AccountGenerator, the function of the
     * accounts step), in a temporary table.
     *
     * @return list<string>
     */
    private function foreignCustomers(RunContext $context, string $orders): array
    {
        // Nothing to compare when no order of a customer is to be checked (the scope of a run of the load scenario has none).
        if (!$this->connection->fetchOne("SELECT 1 FROM $orders o WHERE o.owner_type = 'customer' LIMIT 1")) {
            return [];
        }
        $accounts = new AccountGenerator($context->namespace, $this->people);
        $this->connection->executeStatement('DROP TABLE IF EXISTS demo_verify_customer');
        $this->connection->executeStatement('CREATE TEMP TABLE demo_verify_customer (id text PRIMARY KEY)');
        for ($first = 1; $first <= $context->profile->customers; $first += 10_000) {
            $ids = [];
            for ($number = $first; $number < $first + 10_000 && $number <= $context->profile->customers; ++$number) {
                $ids[] = $accounts->customerId($number);
            }
            $this->connection->executeStatement('INSERT INTO demo_verify_customer (id) SELECT unnest(CAST(? AS text[]))', [Sql::textArray($ids)]);
        }
        $violations = $this->listed('An order of a customer is not of a generated account',
            "SELECT o.number, count(*) OVER () FROM $orders o WHERE o.owner_type = 'customer' AND NOT EXISTS (SELECT 1 FROM demo_verify_customer c WHERE c.id = o.customer_id) ORDER BY o.number");
        $this->connection->executeStatement('DROP TABLE demo_verify_customer');

        return $violations;
    }

    /**
     * The unit price of every line of the sampled orders against the effective price of its variant at the placement:
     * the last history entry not after the placement and the promotion of the variant running then, lowered by the rule
     * of Pricing (PromotionalPrice), and the copy of that promotion on the line.
     *
     * @param int    $every      one order in this many by its index (number − the first number), 1: all
     * @param bool   $loadOrders every order of the load scenario too
     * @param string $orders     the orders to check (a table or a subquery)
     *
     * @return list<string>
     */
    private function linePrices(int $every, bool $loadOrders, string $orders): array
    {
        // The sample is part of the text of the statement (see PricingVerifier::currentPriceNotLastEntry).
        $sample = '';
        if ($every > 1) {
            $sample = \sprintf('(CAST(substr(o.number, 3) AS bigint) - %d) %% %d = 0', OrderNumber::FIRST, $every);
            $sample = ' WHERE '.($loadOrders ? '('.$sample.') OR ('.self::LOAD_ORDER.')' : $sample);
        }
        $rows = $this->connection->iterateAssociative(
            'SELECT o.number, l.unit_gross, l.promotion_id, l.promotion_percent_off, l.regular_unit_gross,
                    (SELECT h.gross_amount FROM pricing_price_history h WHERE h.variant_id = l.variant_id AND h.changed_at <= o.placed_at ORDER BY h.changed_at DESC, h.id DESC LIMIT 1) AS regular,
                    p.id AS active_id, p.percent_off AS active_percent
             FROM '.$orders.' o JOIN ordering_order_line l ON l.order_id = o.id
             LEFT JOIN LATERAL (SELECT pr.id, pr.percent_off FROM pricing_promotion_variant pv JOIN pricing_promotion pr ON pr.id = pv.promotion_id
                                WHERE pv.variant_id = l.variant_id AND pr.starts_at <= o.placed_at AND o.placed_at < pr.ends_at LIMIT 1) p ON true'.$sample.'
             ORDER BY o.number, l.position',
        );
        $numbers = [];
        foreach ($rows as $row) {
            $number = Sql::string($row['number']);
            if (isset($numbers[$number])) {
                continue;
            }
            if (null === $row['regular']) {
                $numbers[$number] = true;
                continue;
            }
            $regular = GrossPrice::pln(Sql::int($row['regular']));
            $effective = null === $row['active_id'] ? $regular : PromotionalPrice::apply($regular, PercentOff::of(Sql::int($row['active_percent'])));
            $copy = [
                null === $row['promotion_id'] ? null : Sql::string($row['promotion_id']),
                null === $row['promotion_percent_off'] ? null : Sql::int($row['promotion_percent_off']),
                null === $row['regular_unit_gross'] ? null : Sql::int($row['regular_unit_gross']),
            ];
            $expected = null === $row['active_id'] ? [null, null, null] : [Sql::string($row['active_id']), Sql::int($row['active_percent']), $regular->amount()];
            if (Sql::int($row['unit_gross']) !== $effective->amount() || $copy !== $expected) {
                $numbers[$number] = true;
            }
        }

        $numbers = array_map('strval', array_keys($numbers));

        return Listing::counted('The unit price of a line is not the effective price of its variant at the placement', $numbers, \count($numbers));
    }
}
