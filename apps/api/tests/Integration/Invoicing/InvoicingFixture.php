<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Orders of the shapes the documents meet, written straight into the tables of Ordering, and the documents read back
 * as rows.
 */
final class InvoicingFixture
{
    /**
     * A shipped order with the given lines and delivery shares; the total gross is their sum.
     *
     * @param list<array{quantity: int, unitGross: int, rateBp: int, discount?: int}> $lines
     * @param list<array{rateBp: int, gross: int}>                                    $delivery
     */
    public static function shippedOrder(
        Connection $connection,
        array $lines = [['quantity' => 1, 'unitGross' => 1_230, 'rateBp' => 2_300]],
        array $delivery = [],
        ?string $billingDetails = null,
        ?string $customerId = null,
        string $shippedAt = '2026-11-06 09:00:00+00',
        bool $personalDataRemoved = false,
    ): string {
        $orderId = $personalDataRemoved
            ? OrderingFixture::order($connection, email: '', fullName: '', street: '', phone: '', customerId: $customerId, paid: true)
            : OrderingFixture::order($connection, customerId: $customerId, paid: true);
        $connection->executeStatement('DELETE FROM ordering_order_line WHERE order_id = ?', [$orderId]);
        $total = 0;
        foreach ($lines as $position => $line) {
            $discount = $line['discount'] ?? 0;
            $gross = $line['unitGross'] * $line['quantity'] - $discount;
            $unitNet = self::netOf($line['unitGross'], $line['rateBp']);
            $net = self::netOf($gross, $line['rateBp']);
            $connection->executeStatement(
                "INSERT INTO ordering_order_line (id, order_id, position, variant_id, product_id, product_name, variant_label, quantity, unit_net, unit_vat, unit_gross, vat_rate_bp, tax_class, line_net, line_vat, line_gross, discount_gross)
                 VALUES (?, ?, ?, ?, ?, ?, 'Standard', ?, ?, ?, ?, ?, 'standard', ?, ?, ?, ?)",
                [Uuid::v7()->toRfc4122(), $orderId, $position, Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), 'Produkt '.($position + 1), $line['quantity'], $unitNet, $line['unitGross'] - $unitNet, $line['unitGross'], $line['rateBp'], $net, $gross - $net, $gross, $discount],
            );
            $total += $gross;
        }
        $deliveryGross = 0;
        $deliveryNet = 0;
        foreach ($delivery as $share) {
            $net = self::netOf($share['gross'], $share['rateBp']);
            $deliveryNet += $net;
            $connection->executeStatement('INSERT INTO ordering_order_delivery_vat (order_id, vat_rate_bp, gross, net, vat) VALUES (?, ?, ?, ?, ?)', [$orderId, $share['rateBp'], $share['gross'], $net, $share['gross'] - $net]);
            $deliveryGross += $share['gross'];
        }
        $total += $deliveryGross;
        $connection->executeStatement(
            "UPDATE ordering_order SET status = 'shipped', shipped_at = ?, billing_details = CAST(? AS jsonb), total_gross = ?, total_net = ?, total_vat = ?,
                delivery_method_id = CASE WHEN ? > 0 THEN gen_random_uuid() END, delivery_method_name = CASE WHEN ? > 0 THEN 'Kurier testowy' END, delivery_gross = ?, delivery_net = ?, delivery_vat = ?
             WHERE id = ?",
            [$shippedAt, $billingDetails, $total, self::netOf($total, 2_300), $total - self::netOf($total, 2_300), $deliveryGross, $deliveryGross, $deliveryGross, $deliveryNet, $deliveryGross - $deliveryNet, $orderId],
        );
        if ($personalDataRemoved) {
            $connection->executeStatement("UPDATE ordering_order SET postal_code = '', city = '' WHERE id = ?", [$orderId]);
        }

        return $orderId;
    }

    /**
     * The staff command of Ordering that registers the return of the order at its stored version: the given pieces by
     * the position of the line (a line left out returns none), or the whole order without them (a part of an order comes back only from a delivered one).
     *
     * @param array<int, int>|null $piecesByPosition
     */
    public static function returnOf(Connection $connection, string $orderId, ?array $piecesByPosition = null): ChangeOrderStatus
    {
        $lines = null;
        if (null !== $piecesByPosition) {
            // A part of an order comes back only from a delivered one: the shipped order is delivered first.
            $connection->executeStatement("UPDATE ordering_order SET status = 'delivered', delivered_at = shipped_at, version = version + 1 WHERE id = ? AND status = 'shipped'", [$orderId]);
            $lines = [];
            foreach ($piecesByPosition as $position => $pieces) {
                $variantId = $connection->fetchOne('SELECT variant_id FROM ordering_order_line WHERE order_id = ? AND position = ?', [$orderId, $position]);
                \assert(\is_string($variantId));
                $lines[] = new ReturnLine($variantId, $pieces);
            }
        }

        return new ChangeOrderStatus($orderId, StaffTransition::Return, OrderingFixture::count($connection, 'SELECT version FROM ordering_order WHERE id = ?', [$orderId]), 'Zwrot od klienta', 'kc-staff-1', 'anna', returnLines: $lines);
    }

    /**
     * @return list<array<string, mixed>> the documents of the order, oldest first, with their JSON decoded
     */
    public static function invoices(Connection $connection, string $orderId): array
    {
        $rows = $connection->fetchAllAssociative('SELECT * FROM invoicing_invoice WHERE order_id = ? ORDER BY issued_at, id', [$orderId]);
        foreach ($rows as &$row) {
            foreach (['seller', 'buyer', 'lines', 'rates'] as $column) {
                \assert(\is_string($row[$column]));
                $row[$column] = json_decode($row[$column], true, flags: \JSON_THROW_ON_ERROR);
            }
        }

        return $rows;
    }

    /**
     * Deletes the documents of the orders and the orders, on a connection that commits.
     *
     * @param list<string> $orderIds
     */
    public static function deleteOrders(Connection $connection, array $orderIds): void
    {
        if ([] === $orderIds) {
            return;
        }
        $connection->executeStatement('DELETE FROM invoicing_invoice_notification WHERE invoice_id IN (SELECT id FROM invoicing_invoice WHERE order_id IN (?))', [$orderIds], [ArrayParameterType::STRING]);
        $connection->executeStatement('DELETE FROM invoicing_invoice WHERE order_id IN (?)', [$orderIds], [ArrayParameterType::STRING]);
        OrderingFixture::deleteOrders($connection, $orderIds);
    }

    /**
     * Net of a gross at a rate, half up, like Pricing (only to fill the columns Invoicing does not read).
     */
    private static function netOf(int $gross, int $rateBp): int
    {
        return intdiv($gross * 10_000 * 2 + (10_000 + $rateBp), (10_000 + $rateBp) * 2);
    }
}
