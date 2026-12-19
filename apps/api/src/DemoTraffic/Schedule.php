<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use Doctrine\DBAL\Connection;

/**
 * What is due now (docs/features/demo-traffic/spec.md, W3–W6): one SQL read per kind of action, only over demo data
 * (orders, requests and reviews of the generator and of the simulator, never the ones of real users), each through an
 * index bounded by a status and a recent time. Whether and when a step happens comes from a hash of the id and the
 * purpose, so every run sees the same decision for the same order and a skipped run only delays the step.
 */
final readonly class Schedule
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * The demo order (its alias) still as the demo data made it: the address of the reserved example domains and never
     * edited in the panel. Data someone typed into a demo order may be real, so no step acts on it, and none sends its
     * mail there (the notifications go asynchronously to the address of the order at the time of the sending).
     */
    public static function untouched(string $order): string
    {
        return "lower(split_part({$order}.email, '@', 2)) IN ('example.com', 'example.net', 'example.org')
            AND NOT EXISTS (SELECT 1 FROM ordering_order_details_change d WHERE d.order_id = {$order}.id)";
    }

    /**
     * A fraction in [0, 1) fixed by the id and the purpose.
     */
    public static function share(string $id, string $purpose): string
    {
        return "(('x' || substr(md5({$id}::text || ':{$purpose}'), 1, 8))::bit(32)::bigint / 4294967296.0)";
    }

    /**
     * The moment the step is due: the column plus a delay between the bounds, in seconds.
     */
    public static function after(string $column, string $id, string $purpose, int $min, int $max): string
    {
        return "{$column} + make_interval(secs => {$min} + ".self::share($id, $purpose).' * '.($max - $min).')';
    }

    /**
     * Payments the buyer completes: 1 to 25 minutes after starting them; 4 % never pay and the order times out on the
     * real path (W3).
     *
     * @return list<array{provider: string, transaction_id: string}>
     */
    public function payments(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{provider: string, transaction_id: string}> $rows */
        $rows = $this->rows(
            'SELECT p.provider, p.provider_payment_id AS transaction_id
            FROM ordering_order o
            JOIN payment_payment p ON p.order_id = o.id AND p.status = \'pending\'
            WHERE o.status = \'new\' AND o.demo AND '.self::untouched('o').' AND o.placed_at > :since
              AND '.self::after('p.created_at', 'o.id', 'pay', 60, 1500).' <= :now
              AND '.self::share('o.id', 'abandon').' >= 0.04
            ORDER BY o.placed_at
            LIMIT :limit',
            $now, $limit, $now->modify('-1 day'),
        );

        return $rows;
    }

    /**
     * Paid orders to ship 2 hours to 3 days after the payment; 2 % of them the staff cancels instead (W4).
     *
     * @return list<array{id: string, version: int, cancel: bool}>
     */
    public function shipments(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string, version: int, cancel: bool}> $rows */
        $rows = $this->rows(
            'SELECT o.id, o.version, '.self::share('o.id', 'staff-cancel').' < 0.02 AS cancel
            FROM ordering_order o
            WHERE o.status = \'paid\' AND o.demo AND '.self::untouched('o').' AND o.placed_at > :since
              AND '.self::after('o.paid_at', 'o.id', 'ship', 7200, 259200).' <= :now
            ORDER BY o.placed_at
            LIMIT :limit',
            $now, $limit, $now->modify('-60 days'),
        );

        return $rows;
    }

    /**
     * Shipped orders delivered 1 to 4 days after the shipment (W4).
     *
     * @return list<array{id: string, version: int}>
     */
    public function deliveries(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string, version: int}> $rows */
        $rows = $this->rows(
            'SELECT o.id, o.version
            FROM ordering_order o
            WHERE o.status = \'shipped\' AND o.demo AND '.self::untouched('o').' AND o.placed_at > :since
              AND '.self::after('o.shipped_at', 'o.id', 'deliver', 86400, 345600).' <= :now
            ORDER BY o.placed_at
            LIMIT :limit',
            $now, $limit, $now->modify('-60 days'),
        );

        return $rows;
    }

    /**
     * Delivered orders whose buyer asks to return or complain, 1 to 14 days after the delivery: 10 % of the orders,
     * 15 % of them complaints, 30 % for one piece of one line (W4). Only deliveries of the last 13 days: the
     * withdrawal is open for 14 days, so an order the generator left without a request is not asked about too late.
     *
     * @return list<array{id: string, owner_type: string, customer_id: ?string, access_token: ?string, complaint: bool, partial: bool, pick: float}>
     */
    public function returnRequests(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string, owner_type: string, customer_id: ?string, access_token: ?string, complaint: bool, partial: bool, pick: float}> $rows */
        $rows = $this->rows(
            'SELECT o.id, o.owner_type, o.customer_id, o.access_token,
                '.self::share('o.id', 'complaint').' < 0.15 AS complaint,
                '.self::share('o.id', 'partial').' < 0.30 AS partial,
                '.self::share('o.id', 'reason').' AS pick
            FROM ordering_order o
            WHERE o.status = \'delivered\' AND o.demo AND '.self::untouched('o').' AND o.placed_at > :since
              AND o.delivered_at > :open
              AND '.self::share('o.id', 'request').' < 0.10
              AND '.self::after('o.delivered_at', 'o.id', 'request', 86400, 1209600).' <= :now
              AND NOT EXISTS (SELECT 1 FROM ordering_return_request r WHERE r.order_id = o.id)
            ORDER BY o.placed_at
            LIMIT :limit',
            $now, $limit, $now->modify('-40 days'), ['open' => $now->modify('-13 days')->format(\DATE_ATOM)],
        );

        return $rows;
    }

    /**
     * Requests the staff decides 1 hour to 4 days after the submission: 40 % of the complaints and 5 % of the
     * withdrawals rejected (W4); only the requests of the last 60 days, so a request left behind never holds the batch.
     *
     * @return list<array{id: string, version: int, kind: string, reject: bool}>
     */
    public function requestDecisions(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string, version: int, kind: string, reject: bool}> $rows */
        $rows = $this->rows(
            'SELECT r.id, r.version, r.kind,
                '.self::share('r.id', 'reject').' < CASE WHEN r.kind = \'complaint\' THEN 0.40 ELSE 0.05 END AS reject
            FROM ordering_return_request r
            JOIN ordering_order o ON o.id = r.order_id
            WHERE r.status = \'submitted\' AND r.demo AND '.self::untouched('o').' AND r.submitted_at > :since
              AND '.self::after('r.submitted_at', 'r.id', 'decide', 3600, 345600).' <= :now
            ORDER BY r.submitted_at
            LIMIT :limit',
            $now, $limit, $now->modify('-60 days'),
        );

        return $rows;
    }

    /**
     * Accepted returns whose refund the staff settles 1 hour to 10 days after the acceptance (W4).
     *
     * @return list<array{order_id: string, version: int, return_id: string}>
     */
    public function returnRefunds(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{order_id: string, version: int, return_id: string}> $rows */
        $rows = $this->rows(
            'SELECT o.id AS order_id, o.version, ret.id AS return_id
            FROM ordering_return_request r
            JOIN ordering_order_return ret ON ret.id = r.return_id
            JOIN ordering_order o ON o.id = r.order_id
            WHERE r.status = \'accepted\' AND r.demo AND '.self::untouched('o').' AND r.submitted_at > :since
              AND ret.refund_completed_at IS NULL AND ret.refund_amount IS NOT NULL
              AND '.self::after('r.decided_at', 'r.id', 'refund', 3600, 864000).' <= :now
            ORDER BY r.submitted_at
            LIMIT :limit',
            $now, $limit, $now->modify('-60 days'),
        );

        return $rows;
    }

    /**
     * Accepted withdrawals the warehouse puts back on the shelf 2 hours to 4 days after the acceptance: 95 % of them,
     * into the first warehouse (W4).
     *
     * @return list<array{order_id: string, version: int, return_id: string, lines: string}>
     */
    public function restocks(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{order_id: string, version: int, return_id: string, lines: string}> $rows */
        $rows = $this->rows(
            'SELECT o.id AS order_id, o.version, ret.id AS return_id, ret.lines
            FROM ordering_return_request r
            JOIN ordering_order_return ret ON ret.id = r.return_id
            JOIN ordering_order o ON o.id = r.order_id
            WHERE r.status = \'accepted\' AND r.demo AND '.self::untouched('o').' AND r.kind = \'withdrawal\' AND r.submitted_at > :since
              AND ret.restocked_at IS NULL
              AND '.self::share('r.id', 'restock').' < 0.95
              AND '.self::after('r.decided_at', 'r.id', 'restock', 7200, 345600).' <= :now
            ORDER BY r.submitted_at
            LIMIT :limit',
            $now, $limit, $now->modify('-60 days'),
        );

        return $rows;
    }

    /**
     * Paid orders the staff cancelled, refunded 1 hour to 10 days after the cancellation (W4).
     *
     * @return list<array{id: string, version: int}>
     */
    public function cancellationRefunds(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string, version: int}> $rows */
        $rows = $this->rows(
            'SELECT o.id, o.version
            FROM ordering_order o
            WHERE o.status = \'cancelled\' AND o.demo AND '.self::untouched('o').' AND o.placed_at > :since
              AND o.cancellation_reason = \'staff\' AND o.refund_amount IS NOT NULL AND o.refund_completed_at IS NULL
              AND '.self::after('o.cancelled_at', 'o.id', 'refund', 3600, 864000).' <= :now
            ORDER BY o.placed_at
            LIMIT :limit',
            $now, $limit, $now->modify('-60 days'),
        );

        return $rows;
    }

    /**
     * Payments that need a refund (paid after the order timed out, paid twice), settled 1 hour to 10 days after (W4).
     *
     * @return list<array{id: string}>
     */
    public function paymentRefunds(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string}> $rows */
        $rows = $this->rows(
            'SELECT p.id
            FROM payment_payment p
            JOIN ordering_order o ON o.id = p.order_id AND o.demo AND '.self::untouched('o').'
            WHERE p.refund_required_reason IS NOT NULL AND p.refund_completed_at IS NULL
              AND '.self::after('p.refund_required_at', 'p.id', 'refund', 3600, 864000).' <= :now
            ORDER BY p.refund_required_at, p.id
            LIMIT :limit',
            $now, $limit,
        );

        return $rows;
    }

    /**
     * Products of delivered orders of customers that the customer rates 1 to 21 days after the delivery: 20 % of the
     * pairs (W6). Only the customers of the demo data (UUID version 5 of the generator), never a real account, and only
     * the deliveries of the last 22 days: an older pair is past its term, and the window bounds the sort of the pairs.
     *
     * @return list<array{product_id: string, customer_id: string, full_name: string, pick: float}>
     */
    public function reviews(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{product_id: string, customer_id: string, full_name: string, pick: float}> $rows */
        $rows = $this->rows(
            'SELECT DISTINCT ON (l.product_id, o.customer_id) l.product_id, o.customer_id, o.full_name,
                '.self::share('o.id || l.product_id::text', 'rating').' AS pick
            FROM ordering_order o
            JOIN ordering_order_line l ON l.order_id = o.id
            WHERE o.status = \'delivered\' AND o.demo AND '.self::untouched('o').' AND o.owner_type = \'customer\' AND o.placed_at > :since
              AND o.delivered_at > :delivered AND substr(o.customer_id, 15, 1) = \'5\'
              AND '.self::share('o.id || l.product_id::text', 'review').' < 0.20
              AND '.self::after('o.delivered_at', 'o.id || l.product_id::text', 'review', 86400, 1814400).' <= :now
              AND NOT EXISTS (SELECT 1 FROM review_product_review v WHERE v.product_id = l.product_id AND v.customer_id = o.customer_id)
            ORDER BY l.product_id, o.customer_id
            LIMIT :limit',
            $now, $limit, $now->modify('-30 days'), ['delivered' => $now->modify('-22 days')->format(\DATE_ATOM)],
        );

        return $rows;
    }

    /**
     * Pending reviews of the demo customers of the last 30 days moderated 10 minutes to 2 days after the submission; 96 %
     * approved (W6).
     *
     * @return list<array{id: string, version: int, approve: bool}>
     */
    public function moderations(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<array{id: string, version: int, approve: bool}> $rows */
        $rows = $this->rows(
            'SELECT v.id, v.version, '.self::share('v.id', 'approve').' < 0.96 AS approve
            FROM review_product_review v
            WHERE v.status = \'pending\' AND v.submitted_at > :since AND substr(v.customer_id, 15, 1) = \'5\'
              AND '.self::after('v.submitted_at', 'v.id', 'moderate', 600, 172800).' <= :now
            ORDER BY v.submitted_at, v.id
            LIMIT :limit',
            $now, $limit, $now->modify('-30 days'),
        );

        return $rows;
    }

    /**
     * @param array<string, string> $more
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, \DateTimeImmutable $now, int $limit, ?\DateTimeImmutable $since = null, array $more = []): array
    {
        $parameters = ['now' => $now->format(\DATE_ATOM), 'limit' => $limit, ...$more];
        if (null !== $since) {
            $parameters['since'] = $since->format(\DATE_ATOM);
        }

        /** @var list<array<string, mixed>> */
        return $this->connection->fetchAllAssociative($sql, $parameters);
    }
}
