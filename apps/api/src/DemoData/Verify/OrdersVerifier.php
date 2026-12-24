<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Accounts\AccountGenerator;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use App\Ordering\Domain\OrderNumber;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\EffectivePrice;
use Doctrine\DBAL\Connection;

/**
 * The order and stock checks of demo-data:verify (steps 5 to 7, spec "Spójność"): every order of the generator exists (the
 * orders with the number index from 0 to the orders of the profile, index = number - the first number); every generated variant has a stock record, its reserved stock is the sum of its active reservations and its last
 * movement is its stock; a paid order has an active reservation and a succeeded payment of its total, and no order has
 * two succeeded payments without a mark for a refund; the lines of an
 * order less its discount and with its delivery are its total, and their sums with the delivery are its totals; an order with a code has its usage; an order of
 * a customer is of a generated account; the delivery of an order is its shares by rate; an order of the generator has a delivery method, a pickup
 * point (and billing details, no shipping address) or a shipping address (a courier order has billing details only of a company; a company of billing details, of any method, has a NIP, and every NIP is one the KSeF accepts), and a tracking number only when shipped (of any method: staff give one, the demo traffic too); its refund is its
 * total; its payment state is the one Order::paymentState() derives; a line of it has the SKU of its variant; the unit price of a line is the
 * effective price of its variant at the placement (the last history entry then, lowered by the best promotion running then
 * by the rule of Pricing) with the copy of that promotion. The line prices of the orders of the generator are checked for
 * every order in the small profiles and for one order in `orders / 100000` (by the index of the order) in the larger ones;
 * every other check is complete. Returns the violations; none means the orders and the stock are consistent.
 *
 * An order past the range of the generator (a customer of the open shop, the load scenario of W13 of
 * docs/features/performance-program/spec.md, a test) is no violation by its origin and the table is not counted: it goes
 * through every integrity check as any order, and the prices of its lines are always checked.
 */
final readonly class OrdersVerifier
{
    private const int ORDERS_PER_PRICED_ORDER = 100_000;
    // An order of the load scenario: a guest with the address of load/lib/flows.js (the generator's guests have person names).
    private const string LOAD_ORDER = "o.owner_type = 'guest' AND o.email LIKE 'load-%@example.com'";
    // The shape of a NIP the KSeF accepts (TNrNIP of the FA(3) schema, D12 of docs/features/invoicing/spec.md): no 0 first, not 00 after it.
    private const string NIP = '^[1-9]([0-9][1-9]|[1-9][0-9])[0-9]{7}$';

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
    public function violations(RunContext $context, ?string $since = null): array
    {
        $seedIds = Sql::textArray($this->seed->ids());
        $scoped = null !== $since;
        if ($scoped) {
            $this->scope($since);
        }
        // The orders and the stock records to check: all of them, or those of the scope (changed since the given moment).
        $orders = $scoped ? '(SELECT x.* FROM demo_verify_order c JOIN ordering_order x ON x.id = c.order_id)' : 'ordering_order';
        $items = $scoped ? '(SELECT x.* FROM demo_verify_variant c JOIN inventory_stock_item x ON x.variant_id = c.variant_id)' : 'inventory_stock_item';
        $lines = $scoped ? '(SELECT x.* FROM demo_verify_order c JOIN ordering_order_line x ON x.order_id = c.order_id)' : 'ordering_order_line';
        $payments = $scoped ? '(SELECT x.* FROM demo_verify_order c JOIN payment_payment x ON x.order_id = c.order_id)' : 'payment_payment';
        $reserving = $scoped ? ' AND l.variant_id IN (SELECT variant_id FROM demo_verify_variant)' : '';
        // The last movement of every variant in one pass (a sort of the movements, not a lookup per variant); of the variants of the scope, a lookup each.
        $last = $scoped
            ? 'SELECT s.variant_id, count(*) OVER () FROM '.$items.' s JOIN LATERAL (SELECT m.physical_after, m.reserved_after FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id ORDER BY m.occurred_at DESC, m.id DESC LIMIT 1) l ON true'
            : 'SELECT s.variant_id, count(*) OVER () FROM inventory_stock_item s JOIN (SELECT DISTINCT ON (variant_id) variant_id, physical_after, reserved_after FROM inventory_stock_movement ORDER BY variant_id, occurred_at DESC, id DESC) l ON l.variant_id = s.variant_id';

        return [
            ...$this->generatorOrders($context),
            ...($scoped ? [] : $this->variantsWithoutStock($seedIds)),
            ...$this->listed('The reserved stock of a variant is not the sum of its active reservations (variants)',
                "SELECT s.variant_id, count(*) OVER () FROM $items s
                 LEFT JOIN (SELECT l.variant_id, sum(l.quantity) AS quantity FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE r.status = 'active'$reserving GROUP BY l.variant_id) a ON a.variant_id = s.variant_id
                 WHERE s.reserved <> coalesce(a.quantity, 0) ORDER BY s.variant_id"),
            ...$this->listed('The last movement of a variant is not its stock (variants)',
                $last.' WHERE (l.physical_after, l.reserved_after) IS DISTINCT FROM (s.physical, s.reserved) ORDER BY s.variant_id'),
            // S1 of docs/features/warehouses/spec.md: the warehouses of a variant hold its physical stock (CHECK keeps each ≥ 0).
            ...$this->listed('The warehouses of a variant do not hold its physical stock (variants)',
                'SELECT s.variant_id, count(*) OVER () FROM '.$items.' s LEFT JOIN LATERAL (SELECT sum(w.physical) AS physical FROM inventory_warehouse_stock w WHERE w.variant_id = s.variant_id) w ON true
                 WHERE s.physical <> coalesce(w.physical, 0) ORDER BY s.variant_id'),
            ...$this->listed('A paid order has no active reservation',
                "SELECT o.number, count(*) OVER () FROM $orders o WHERE o.status = 'paid' AND NOT EXISTS (SELECT 1 FROM inventory_reservation r WHERE r.reservation_key = o.id::text AND r.status = 'active') ORDER BY o.number"),
            // The totals of an order are its lines with its delivery; the discounts of the lines are the discount of the code
            // and the one of the cart promotion together (Order::assertDiscount, R14 of docs/features/discount-codes/spec.md).
            ...$this->listed('The lines of an order less its discount and with its delivery are not its total',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o JOIN (SELECT order_id, sum(unit_gross * quantity) AS value, sum(discount_gross) AS discount, sum(line_net) AS net, sum(line_vat) AS vat, sum(line_gross) AS gross FROM '.$lines.' GROUP BY order_id) l ON l.order_id = o.id
                 WHERE l.value - l.discount + o.delivery_gross <> o.total_gross OR l.discount <> coalesce(o.discount_gross, 0) + coalesce(o.cart_promotion_gross, 0)
                    OR (l.net + o.delivery_net, l.vat + o.delivery_vat, l.gross + o.delivery_gross) IS DISTINCT FROM (o.total_net, o.total_vat, o.total_gross) ORDER BY o.number'),
            ...$this->listed('The delivery of an order is not the sum of its shares by VAT rate (or a share has a rate no line has)',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o
                 LEFT JOIN (SELECT order_id, count(*) AS shares, sum(gross) AS gross, sum(net) AS net, sum(vat) AS vat FROM ordering_order_delivery_vat GROUP BY order_id) v ON v.order_id = o.id
                 WHERE (coalesce(v.shares, 0) = 0) <> (o.delivery_gross = 0) OR (coalesce(v.gross, 0), coalesce(v.net, 0), coalesce(v.vat, 0)) <> (o.delivery_gross, o.delivery_net, o.delivery_vat)
                    OR EXISTS (SELECT 1 FROM ordering_order_delivery_vat s WHERE s.order_id = o.id AND NOT EXISTS (SELECT 1 FROM ordering_order_line l WHERE l.order_id = o.id AND l.vat_rate_bp = s.vat_rate_bp))
                 ORDER BY o.number'),
            ...$this->listed('An order of the generator has no delivery method, or its pickup point, shipping address, billing details or tracking number do not fit its method and status',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o LEFT JOIN delivery_method m ON m.id = o.delivery_method_id
                 WHERE '.self::inRange('o', (string) $context->profile->orders)." AND (
                       o.delivery_method_id IS NULL OR o.delivery_method_name IS NULL
                    OR (m.id IS NOT NULL AND (m.kind = 'pickup_point') <> (o.pickup_point IS NOT NULL))
                    OR (o.pickup_point IS NULL AND (o.street IS NULL OR o.postal_code IS NULL OR o.city IS NULL
                        OR (o.billing_details IS NOT NULL AND o.billing_details->>'type' IS DISTINCT FROM 'company')))
                    OR ((o.billing_details->>'type' = 'company' OR o.billing_details->>'nip' IS NOT NULL) AND coalesce(o.billing_details->>'nip', '') !~ '".self::NIP."')
                    OR (o.pickup_point IS NOT NULL AND (o.street IS NOT NULL OR o.billing_details IS NULL
                        OR NOT jsonb_exists_all(o.pickup_point, ARRAY['code', 'name', 'street', 'postalCode', 'city', 'openingHours'])
                        OR EXISTS (SELECT 1 FROM jsonb_each(o.pickup_point) p WHERE jsonb_typeof(p.value) <> 'string' OR p.value = '\"\"'::jsonb)))
                    OR (o.tracking_number IS NOT NULL AND (o.shipped_at IS NULL OR o.tracking_number !~ '^[A-Za-z0-9-]{1,40}$'))
                 ) ORDER BY o.number"),
            // The requests of an order are numbered in the order they came in (ReturnRequest::submit takes the next number).
            ...$this->listed('The requests of an order of the generator are not numbered in the order they were submitted',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o
                 WHERE '.self::inRange('o', (string) $context->profile->orders).' AND EXISTS (
                     SELECT 1 FROM ordering_return_request r JOIN ordering_return_request p ON p.order_id = r.order_id AND p.sequence < r.sequence
                     WHERE r.order_id = o.id AND p.submitted_at >= r.submitted_at)
                 ORDER BY o.number'),
            // The refund of a cancellation is the total; the refunds of the returns together the value of the returned pieces
            // by Order::refundOf() (half up), with the delivery once every piece came back (the order is `returned`).
            ...$this->listed('A refund of an order of the generator is not its gross total (a cancellation) or the value of its returned pieces (the returns)',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o
                 JOIN LATERAL (SELECT sum(r.refund_amount) AS refunds FROM ordering_order_return r WHERE r.order_id = o.id) t ON true
                 WHERE '.self::inRange('o', (string) $context->profile->orders).' AND ((o.refund_amount IS NOT NULL AND o.refund_amount <> o.total_gross)
                    OR (t.refunds IS NOT NULL AND t.refunds <> CASE WHEN o.status = \'returned\' THEN o.delivery_gross ELSE 0 END + (
                        SELECT sum((2 * l.line_gross * coalesce(q.returned, 0) + l.quantity) / (2 * l.quantity))
                        FROM ordering_order_line l
                        LEFT JOIN (SELECT e->>\'variantId\' AS variant_id, sum(CAST(e->>\'quantity\' AS int)) AS returned
                                   FROM ordering_order_return r CROSS JOIN LATERAL jsonb_array_elements(r.lines) e WHERE r.order_id = o.id GROUP BY 1) q ON q.variant_id = l.variant_id::text
                        WHERE l.order_id = o.id)))
                 ORDER BY o.number'),
            // Order::paymentState() on the columns: a refund not transferred (of the cancellation or of a return), then a new order, one never paid, one with nothing refunded, the refunded one.
            ...$this->listed('The payment state of an order is not the one its status, payment and refunds give',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o
                 WHERE o.payment_state IS DISTINCT FROM CASE
                     WHEN (o.refund_amount IS NOT NULL AND o.refund_completed_at IS NULL) OR EXISTS (SELECT 1 FROM ordering_order_return r WHERE r.order_id = o.id AND r.refund_completed_at IS NULL) THEN \'refund_pending\'
                     WHEN o.status = \'new\' THEN \'awaiting\'
                     WHEN o.paid_at IS NULL THEN \'unpaid\'
                     WHEN o.refund_amount IS NULL AND NOT EXISTS (SELECT 1 FROM ordering_order_return r WHERE r.order_id = o.id) THEN \'paid\'
                     WHEN o.status IN (\'cancelled\', \'returned\') THEN \'refunded\'
                     ELSE \'partially_refunded\' END
                 ORDER BY o.number'),
            // The SKU of the variant at the placement; a variant the generator wrote keeps it (an order of the generator only: the shop lets staff change a SKU later).
            ...$this->listed('A line of an order of the generator has not the SKU of its variant',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o JOIN '.$lines.' l ON l.order_id = o.id JOIN catalog_product_variant v ON v.id = l.variant_id
                 WHERE '.self::inRange('o', (string) $context->profile->orders).' AND l.sku IS DISTINCT FROM v.sku ORDER BY o.number'),
            ...$this->listed('A paid order has no succeeded payment of its total',
                "SELECT o.number, count(*) OVER () FROM $orders o WHERE o.paid_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payment_payment p WHERE p.id = o.payment_id AND p.order_id = o.id AND p.status = 'succeeded' AND p.amount = o.total_gross) ORDER BY o.number"),
            // P5 of docs/features/payment/spec.md: one succeeded payment pays the order, an exceptional second one is kept
            // with its mark for a refund (refund_required_reason). The payments are grouped first and only the orders found
            // are joined (each table read once, whatever the number of the violations).
            ...$this->listed('An order has two or more succeeded payments without a mark for a refund (paid twice)',
                "SELECT o.number, count(*) OVER () FROM (SELECT p.order_id FROM $payments p WHERE p.status = 'succeeded' AND p.refund_required_reason IS NULL GROUP BY p.order_id HAVING count(*) > 1) d
                 JOIN ordering_order o ON o.id = d.order_id ORDER BY o.number"),
            ...$this->listed('An order with a discount code has no usage of the code',
                'SELECT o.number, count(*) OVER () FROM '.$orders.' o WHERE o.discount_code IS NOT NULL AND NOT EXISTS (SELECT 1 FROM pricing_discount_code_usage u JOIN pricing_discount_code c ON c.id = u.code_id WHERE u.order_id = o.id AND c.code = o.discount_code) ORDER BY o.number'),
            ...$this->foreignCustomers($context, $orders),
            ...$this->linePrices($scoped ? 1 : self::priceSample($context->profile->orders), $context->profile->orders, $orders),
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
     * The orders of the generator are the ones whose number index (the number less the first number) is from 0 to the orders
     * of the profile: all of them have to exist. Orders past that range are not counted.
     *
     * @return list<string>
     */
    private function generatorOrders(RunContext $context): array
    {
        $expected = $context->profile->orders;
        $existing = Sql::int($this->connection->fetchOne(
            'SELECT count(*) FROM ordering_order o WHERE '.self::inRange('o'),
            [$expected],
        ));

        return $existing === $expected ? [] : [\sprintf('The profile %s has %d orders of the generator, %d of them exist.', $context->profile->name, $expected, $existing)];
    }

    /**
     * The condition "the order of the alias is of the generator": its number index (the number less the first number) is from 0
     * to below the orders of the profile (the parameter, or the bound value when the query is built by sprintf).
     */
    private static function inRange(string $alias, string $parameter = '?'): string
    {
        $index = \sprintf('CAST(substr(%s.number, 3) AS bigint) - %d', $alias, OrderNumber::FIRST);

        return \sprintf('(%1$s >= 0 AND %1$s < %2$s)', $index, $parameter);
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
    private function variantsWithoutStock(string $seedIds): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT d.name, count(*) OVER () FROM (SELECT DISTINCT p.name FROM catalog_product_variant v JOIN catalog_product p ON p.id = v.product_id
             WHERE NOT (p.id = ANY(?::uuid[])) AND NOT EXISTS (SELECT 1 FROM inventory_stock_item s WHERE s.variant_id = v.id)) d ORDER BY d.name LIMIT '.(Listing::SHOWN + 1),
            [$seedIds],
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
     * account generator), in a temporary table.
     *
     * @return list<string>
     */
    private function foreignCustomers(RunContext $context, string $orders): array
    {
        // Only the orders of the generator refer to its accounts: an order of the shop is of any customer. Nothing to compare
        // when no order of a customer of the generator is to be checked (the scope of a run of the load scenario has none).
        $range = self::inRange('o', (string) $context->profile->orders);
        if (!$this->connection->fetchOne("SELECT 1 FROM $orders o WHERE o.owner_type = 'customer' AND $range LIMIT 1")) {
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
        // The ids of every customer of the profile, joined with the orders: without statistics of a temporary table the
        // planner guesses the selectivity of the join.
        $this->connection->executeStatement('ANALYZE demo_verify_customer');
        $violations = $this->listed('An order of a customer is not of a generated account',
            "SELECT o.number, count(*) OVER () FROM $orders o WHERE o.owner_type = 'customer' AND $range AND NOT EXISTS (SELECT 1 FROM demo_verify_customer c WHERE c.id = o.customer_id) ORDER BY o.number");
        $this->connection->executeStatement('DROP TABLE demo_verify_customer');

        return $violations;
    }

    /**
     * The unit price of every line of the sampled orders against the effective price of its variant at the placement:
     * the last history entry not after the placement lowered by the best of the catalog promotions covering the variant
     * then (of the variant or of a category), by the rule of Pricing (EffectivePrice), and the copy of that promotion on the line.
     *
     * @param int    $every     one order of the generator in this many by its index (number − the first number), 1: all
     * @param int    $generated the orders of the generator: an order with an index past them is always checked
     * @param string $orders    the orders to check (a table or a subquery)
     *
     * @return list<string>
     */
    private function linePrices(int $every, int $generated, string $orders): array
    {
        // The sample is part of the text of the statement (see PricingVerifier::currentPriceNotLastEntry).
        $sample = '';
        if ($every > 1) {
            $sample = \sprintf('(CAST(substr(o.number, 3) AS bigint) - %d) %% %d = 0', OrderNumber::FIRST, $every);
            $sample = ' WHERE '.$sample.' OR NOT ('.self::inRange('o', (string) $generated).')';
        }
        $rows = $this->connection->iterateAssociative(
            'SELECT o.number, l.position, l.unit_gross, l.promotion_id, l.promotion_percent_off, l.promotion_amount_off, l.regular_unit_gross,
                    (SELECT h.gross_amount FROM pricing_price_history h WHERE h.variant_id = l.variant_id AND h.changed_at <= o.placed_at ORDER BY h.changed_at DESC, h.id DESC LIMIT 1) AS regular,
                    '.CatalogPromotionRows::columns('p', 'active_').'
             FROM '.$orders.' o JOIN ordering_order_line l ON l.order_id = o.id'.CatalogPromotionRows::join('l.variant_id', 'o.placed_at', 'p').$sample.'
             ORDER BY o.number, l.position',
        );
        // The rows of one line are next to each other (the order of the statement): each line is checked once its last row
        // has come, so the memory holds one line, not every line of the scope (#1607).
        /** @var array<string, true> $numbers */
        $numbers = [];
        $key = null;
        $line = null;
        $promotions = [];
        foreach ($rows as $row) {
            $rowKey = Sql::string($row['number']).'/'.Sql::int($row['position']);
            if ($rowKey !== $key) {
                if (null !== $line) {
                    $this->checkLinePrice($line, $promotions, $numbers);
                }
                $key = $rowKey;
                $line = $row;
                $promotions = [];
            }
            $promotion = CatalogPromotionRows::promotion($row, 'active_');
            if (null !== $promotion) {
                $promotions[] = $promotion;
            }
        }
        if (null !== $line) {
            $this->checkLinePrice($line, $promotions, $numbers);
        }

        $numbers = array_map('strval', array_keys($numbers));

        return Listing::counted('The unit price of a line is not the effective price of its variant at the placement', $numbers, \count($numbers));
    }

    /**
     * Adds the number of the order of a line to $numbers when the unit price of the line or its copy of the promotion is
     * not the effective price of its variant at the placement (see linePrices).
     *
     * @param array<string, mixed>   $row        the first row of the line
     * @param list<CatalogPromotion> $promotions the promotions covering its variant at the placement
     * @param array<string, true>    $numbers
     */
    private function checkLinePrice(array $row, array $promotions, array &$numbers): void
    {
        $number = Sql::string($row['number']);
        if (isset($numbers[$number])) {
            return;
        }
        if (null === $row['regular']) {
            $numbers[$number] = true;

            return;
        }
        $regular = GrossPrice::pln(Sql::int($row['regular']));
        [$effective, $winner] = EffectivePrice::best($regular, $promotions);
        $copy = [
            null === $row['promotion_id'] ? null : Sql::string($row['promotion_id']),
            null === $row['promotion_percent_off'] ? null : Sql::int($row['promotion_percent_off']),
            null === $row['promotion_amount_off'] ? null : Sql::int($row['promotion_amount_off']),
            null === $row['regular_unit_gross'] ? null : Sql::int($row['regular_unit_gross']),
        ];
        $expected = null === $winner ? [null, null, null, null] : [
            $winner->id->toString(),
            BenefitKind::Percent === $winner->benefit->kind() ? $winner->benefit->value() : null,
            BenefitKind::Amount === $winner->benefit->kind() ? $winner->benefit->value() : null,
            $regular->amount(),
        ];
        if (Sql::int($row['unit_gross']) !== $effective->amount() || $copy !== $expected) {
            $numbers[$number] = true;
        }
    }
}
