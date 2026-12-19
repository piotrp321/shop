<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use Doctrine\DBAL\Connection;

/**
 * The reads that pick what the simulated people do (docs/features/demo-traffic/spec.md, W1, W2, W4–W6). Each one is a
 * short read through an index: a random moment, then the first row at or after it. Buyers, staff members and texts
 * come from the demo data itself, so the simulator has no dictionaries of its own and never touches the data of a
 * real user.
 */
final readonly class Market
{
    /** The reasons of a rejection when the demo data has no rejected request of the kind. */
    private const array REJECTION_REASONS = [
        'withdrawal' => 'Produkt nosi ślady użytkowania wykraczające poza sprawdzenie jego cech.',
        'complaint' => 'Oględziny nie potwierdziły wady; uszkodzenie powstało w wyniku niewłaściwego użytkowania.',
    ];
    /** The descriptions of a complaint when the demo data has no request of the reason. */
    private const array COMPLAINT_DESCRIPTIONS = [
        'damaged' => 'Paczka dotarła zgnieciona, a produkt ma pęknięcie na obudowie.',
        'defective' => 'Produkt przestał działać po kilku dniach zwykłego używania.',
        'not_as_described' => 'Produkt różni się od opisu w sklepie wymiarami i materiałem.',
        'wrong_item' => 'W paczce był inny produkt niż ten, który zamówiłem.',
    ];

    private const int WEEK_SECONDS = 604800;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * The expected number of orders in the window ending now (W1): the mean of the same window of the week in the four
     * latest weeks of the generated history, counting only the orders of the generator (UUID version 5). Never the
     * orders of the simulator: a rate fed by its own result would keep every refused order and missed run for good and
     * fade towards zero.
     */
    public function expectedOrders(\DateTimeImmutable $now, int $windowSeconds): float
    {
        // The latest generated order: the index of the time read backwards, past the orders placed since the generation.
        $last = $this->connection->fetchOne(
            'SELECT placed_at FROM ordering_order WHERE demo AND substr(id::text, 15, 1) = \'5\' ORDER BY placed_at DESC, id DESC LIMIT 1',
        );
        if (!\is_string($last)) {
            return 0.0;
        }
        $first = max(1, (int) ceil(($now->getTimestamp() - new \DateTimeImmutable($last)->getTimestamp()) / self::WEEK_SECONDS));
        $total = 0;
        for ($week = $first; $week < $first + 4; ++$week) {
            $end = $now->modify("-{$week} weeks");
            $count = $this->connection->fetchOne(
                'SELECT count(*) FROM ordering_order WHERE placed_at > ? AND placed_at <= ? AND demo AND substr(id::text, 15, 1) = \'5\'',
                [$end->modify("-{$windowSeconds} seconds")->format(\DATE_ATOM), $end->format(\DATE_ATOM)],
            );
            $total += is_numeric($count) ? (int) $count : 0;
        }

        return $total / 4;
    }

    /**
     * An earlier demo order of a customer or a guest, from the last two years: the buyer comes back with its contact
     * data, address, delivery method and invoice details. Only an order with an address of the reserved example domains
     * and never edited in the panel: data someone typed into a demo order may be real, and it is neither copied nor
     * mailed to.
     *
     * @return array{id: string, owner_type: string, customer_id: ?string, email: string, full_name: string, phone: string, street: ?string, postal_code: ?string, city: ?string, delivery_method_id: ?string, billing_details: ?string}|null
     */
    public function returningBuyer(bool $customer, \DateTimeImmutable $now): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, owner_type, customer_id, email, full_name, phone, street, postal_code, city, delivery_method_id, billing_details
            FROM ordering_order
            WHERE placed_at >= ? AND demo AND owner_type = ?'.($customer ? ' AND substr(customer_id, 15, 1) = \'5\'' : '').'
              AND lower(split_part(email, \'@\', 2)) IN (\'example.com\', \'example.net\', \'example.org\')
              AND NOT EXISTS (SELECT 1 FROM ordering_order_details_change d WHERE d.order_id = ordering_order.id)
            ORDER BY placed_at, id
            LIMIT 1',
            [self::randomMoment($now, 730), $customer ? 'customer' : 'guest'],
        );

        /** @var array{id: string, owner_type: string, customer_id: ?string, email: string, full_name: string, phone: string, street: ?string, postal_code: ?string, city: ?string, delivery_method_id: ?string, billing_details: ?string}|null */
        return false === $row ? null : $row;
    }

    /**
     * A variant bought in the last 30 days, so the bestsellers sell more.
     */
    public function popularVariant(\DateTimeImmutable $now): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT l.variant_id FROM ordering_order_line l
            WHERE l.order_id = (SELECT o.id FROM ordering_order o WHERE o.placed_at >= ? ORDER BY o.placed_at, o.id LIMIT 1)
            ORDER BY random() LIMIT 1',
            [self::randomMoment($now, 30)],
        );

        return \is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * Any variant of the catalog: the long tail.
     */
    public function anyVariant(): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM catalog_product_variant WHERE id >= ? ORDER BY id LIMIT 1',
            [self::randomUuid()],
        );

        return \is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * A discount code valid now, if the shop has one.
     */
    public function activeCode(\DateTimeImmutable $now): ?string
    {
        $code = $this->connection->fetchOne(
            'SELECT code FROM pricing_discount_code
            WHERE enabled AND (starts_at IS NULL OR starts_at <= :now) AND (ends_at IS NULL OR ends_at > :now)
            ORDER BY random() LIMIT 1',
            ['now' => $now->format(\DATE_ATOM)],
        );

        return \is_string($code) && '' !== $code ? $code : null;
    }

    public function pickupPoint(): ?string
    {
        $id = $this->connection->fetchOne('SELECT id FROM delivery_pickup_point WHERE id >= ? ORDER BY id LIMIT 1', [self::randomUuid()])
            ?: $this->connection->fetchOne('SELECT id FROM delivery_pickup_point ORDER BY id LIMIT 1');

        return \is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * The generated staff members (UUID version 5) who handled the latest demo orders, for the actions of the staff:
     * never a real account that touched a demo order in the panel.
     *
     * @return list<array{staff_id: string, staff_username: string}>
     */
    public function staff(): array
    {
        /** @var list<array{staff_id: string, staff_username: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT DISTINCT c.staff_id, c.staff_username
            FROM ordering_order_status_change c
            WHERE c.order_id IN (SELECT o.id FROM ordering_order o WHERE o.status = \'delivered\' AND o.demo ORDER BY o.placed_at DESC LIMIT 50)
              AND c.actor_type = \'staff\' AND substr(c.staff_id, 15, 1) = \'5\' AND c.staff_username IS NOT NULL',
        );
    }

    /**
     * The warehouse the returned goods go back to.
     */
    public function mainWarehouse(): ?string
    {
        $id = $this->connection->fetchOne('SELECT id FROM inventory_warehouse ORDER BY priority, code LIMIT 1');

        return \is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * The text of an earlier demo request of the reason; without one, a fixed text for a complaint, which needs a
     * description, and none for a withdrawal.
     */
    public function requestDescription(string $reason, \DateTimeImmutable $now): ?string
    {
        return $this->sample(
            'SELECT description FROM ordering_return_request
            WHERE submitted_at >= ? AND demo AND reason = ? AND description IS NOT NULL
            ORDER BY submitted_at, id LIMIT 1',
            $now, $reason,
        ) ?? self::COMPLAINT_DESCRIPTIONS[$reason] ?? null;
    }

    /**
     * The reason the staff gave for an earlier rejected demo request of the kind, or a fixed one: a rejection needs a
     * reason, and the demo data may have none of the kind.
     */
    public function rejectionReason(string $kind, \DateTimeImmutable $now): string
    {
        return $this->sample(
            'SELECT rejection_reason FROM ordering_return_request
            WHERE submitted_at >= ? AND demo AND kind = ? AND status = \'rejected\' AND rejection_reason IS NOT NULL
            ORDER BY submitted_at, id LIMIT 1',
            $now, $kind,
        ) ?? self::REJECTION_REASONS[$kind] ?? self::REJECTION_REASONS['withdrawal'];
    }

    /**
     * The body of an earlier review with the rating, or null.
     */
    public function reviewBody(int $rating, \DateTimeImmutable $now): ?string
    {
        return $this->sample(
            'SELECT body FROM review_product_review
            WHERE submitted_at >= ? AND rating = ? AND body IS NOT NULL AND substr(customer_id, 15, 1) = \'5\'
            ORDER BY submitted_at, id LIMIT 1',
            $now, $rating,
        );
    }

    /**
     * The variants of the list whose stock to sell is at most the threshold.
     *
     * @param list<string> $variantIds
     *
     * @return list<string>
     */
    public function lowStock(array $variantIds, int $threshold): array
    {
        if ([] === $variantIds) {
            return [];
        }

        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT variant_id FROM inventory_stock_item WHERE variant_id IN (?) AND physical - reserved <= ? ORDER BY variant_id',
            [array_values(array_unique($variantIds)), $threshold],
            [\Doctrine\DBAL\ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER],
        );
    }

    /**
     * The first text after a random moment of the last year, or, when the moment fell after the last one, the first of
     * the year: so a sparse sample (few rejections, few reviews of a rating) still yields a text when there is one.
     */
    private function sample(string $sql, \DateTimeImmutable $now, int|string $key): ?string
    {
        $text = $this->connection->fetchOne($sql, [self::randomMoment($now, 365), $key])
            ?: $this->connection->fetchOne($sql, [$now->modify('-365 days')->format(\DATE_ATOM), $key]);

        return \is_string($text) && '' !== $text ? $text : null;
    }

    private static function randomMoment(\DateTimeImmutable $now, int $days): string
    {
        return $now->modify('-'.random_int(0, $days * 86400).' seconds')->format(\DATE_ATOM);
    }

    private static function randomUuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }
}
