<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Query\GetOrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoiceBilling;
use App\Ordering\Application\Query\OrderForInvoiceDeliveryShare;
use App\Ordering\Application\Query\OrderForInvoiceLine;
use App\Ordering\Application\Query\OrderForInvoiceReturn;
use App\Ordering\Application\Query\OrderForInvoiceReturnLine;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The order as Invoicing copies it, through query.bus on shop_test (rolled back after each test).
 */
final class GetOrderForInvoiceHandlerTest extends KernelTestCase
{
    public function testAShippedOrderIsGivenWithItsBuyerLinesDeliveryAndDates(): void
    {
        $connection = $this->connection();
        $orderId = OrderingFixture::order($connection, customerId: 'kc-invoice-1', placedAt: '2026-11-05 12:00:00+00:00', paid: true, paidAt: '2026-11-05 12:10:00+00:00', deliveryGross: 1_999);
        $connection->executeStatement(
            "UPDATE ordering_order SET status = 'shipped', shipped_at = '2026-11-06 09:00:00+00', demo = true,
                billing_details = '{\"type\":\"company\",\"name\":\"Firma\",\"nip\":\"5260250274\",\"street\":\"Długa 2\",\"postalCode\":\"00-951\",\"city\":\"Kraków\"}'
             WHERE id = ?",
            [$orderId],
        );

        $order = $this->ask($orderId);

        self::assertInstanceOf(OrderForInvoice::class, $order);
        self::assertSame('shipped', $order->status);
        self::assertTrue($order->demo);
        self::assertSame('kc-invoice-1', $order->customerId);
        self::assertEquals(new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), $order->paidAt);
        self::assertEquals(new \DateTimeImmutable('2026-11-06 09:00:00+00:00'), $order->shippedAt);
        self::assertNull($order->returnedAt);
        self::assertFalse($order->personalDataRemoved);
        self::assertSame(['jan@example.com', 'Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'], [$order->email, $order->fullName, $order->street, $order->postalCode, $order->city, $order->country]);
        self::assertEquals(new OrderForInvoiceBilling('company', 'Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL'), $order->billing);
        self::assertEquals([new OrderForInvoiceLine('Kubek', 'Standard', 1, 1_230, 2_300, 0, 1_230)], $order->lines);
        self::assertSame('Kurier testowy', $order->deliveryMethodName);
        self::assertEquals([new OrderForInvoiceDeliveryShare(2_300, 1_999)], $order->deliveryShares);
        self::assertSame([3_229, 'PLN'], [$order->totalGross, $order->currency]);
        self::assertSame([], $order->returns);
    }

    /**
     * An order to a pickup point has no shipping address: the buyer has the address of its required billing details
     * (docs/features/checkout-delivery/spec.md, D12).
     */
    public function testAnOrderToAPickupPointHasTheAddressOfItsBillingDetails(): void
    {
        $connection = $this->connection();
        $orderId = OrderingFixture::order($connection, paid: true);
        $connection->executeStatement(
            "UPDATE ordering_order SET street = NULL, postal_code = NULL, city = NULL,
                pickup_point = '{\"code\":\"KRA001\",\"name\":\"Punkt Rynek\",\"street\":\"Rynek 1\",\"postalCode\":\"31-042\",\"city\":\"Kraków\",\"openingHours\":\"pn–pt 8–20\"}',
                billing_details = '{\"type\":\"person\",\"name\":\"Jan Kowalski\",\"nip\":null,\"street\":\"Polna 2\",\"postalCode\":\"31-000\",\"city\":\"Kraków\"}'
             WHERE id = ?",
            [$orderId],
        );

        $order = $this->ask($orderId);

        self::assertInstanceOf(OrderForInvoice::class, $order);
        self::assertSame(['Jan Kowalski', 'Polna 2', '31-000', 'Kraków', 'PL'], [$order->fullName, $order->street, $order->postalCode, $order->city, $order->country]);
        self::assertEquals(new OrderForInvoiceBilling('person', 'Jan Kowalski', null, 'Polna 2', '31-000', 'Kraków', 'PL'), $order->billing);
    }

    public function testAnOrderCarriesItsReturnsOldestFirstEachWithItsOwnRefund(): void
    {
        $connection = $this->connection();
        $orderId = OrderingFixture::order($connection, placedAt: '2026-11-05 12:00:00+00:00', paid: true, paidAt: '2026-11-05 12:10:00+00:00', deliveryGross: 1_999);
        $variantId = $connection->fetchOne('SELECT variant_id FROM ordering_order_line WHERE order_id = ?', [$orderId]);
        self::assertIsString($variantId);
        $connection->executeStatement(
            "UPDATE ordering_order SET status = 'returned', shipped_at = '2026-11-06 09:00:00+00', returned_at = '2026-11-09 09:00:00+00',
                pending_refund_amount = 3229, pending_refund_due_at = '2026-11-23 09:00:00+00' WHERE id = ?",
            [$orderId],
        );
        $connection->executeStatement('UPDATE ordering_order_line SET quantity = 2, line_net = 2000, line_vat = 460, line_gross = 2460 WHERE order_id = ?', [$orderId]);
        foreach ([[1, 1, 1_230, '2026-11-08 09:00:00+00'], [2, 1, 1_230 + 1_999, '2026-11-09 09:00:00+00']] as [$sequence, $quantity, $refund, $at]) {
            $connection->insert('ordering_order_return', [
                'id' => Uuid::v7()->toRfc4122(),
                'order_id' => $orderId,
                'sequence' => $sequence,
                'registered_at' => $at,
                'staff_id' => 'kc-staff-1',
                'staff_username' => 'anna',
                'note' => 'Zwrot',
                'lines' => json_encode([['variantId' => $variantId, 'quantity' => $quantity]], \JSON_THROW_ON_ERROR),
                'refund_amount' => $refund,
                'refund_due_at' => '2026-11-23 09:00:00+00',
            ]);
        }

        $order = $this->ask($orderId);

        self::assertInstanceOf(OrderForInvoice::class, $order);
        self::assertSame('returned', $order->status);
        self::assertEquals(new \DateTimeImmutable('2026-11-09 09:00:00+00:00'), $order->returnedAt);
        self::assertSame([1, 2], array_map(static fn (OrderForInvoiceReturn $return): int => $return->sequence, $order->returns));
        self::assertSame([false, true], array_map(static fn (OrderForInvoiceReturn $return): bool => $return->deliveryReturned, $order->returns));
        self::assertSame([1_230, 3_229], array_map(static fn (OrderForInvoiceReturn $return): int => $return->refundGross, $order->returns));
        self::assertEquals([new OrderForInvoiceReturnLine(1, 1_230)], $order->returns[0]->lines);
        self::assertEquals([new OrderForInvoiceReturnLine(1, 1_230)], $order->returns[1]->lines);
    }

    public function testAnOrderAfterTheRetentionHasNoBuyer(): void
    {
        $connection = $this->connection();
        $orderId = OrderingFixture::order($connection, email: '', fullName: '', street: '', phone: '');
        $connection->executeStatement("UPDATE ordering_order SET postal_code = '', city = '' WHERE id = ?", [$orderId]);

        $order = $this->ask($orderId);

        self::assertInstanceOf(OrderForInvoice::class, $order);
        self::assertTrue($order->personalDataRemoved);
        self::assertNull($order->email);
        self::assertSame(['', '', '', ''], [$order->fullName, $order->street, $order->postalCode, $order->city]);
        self::assertNull($order->billing);
        self::assertFalse($order->demo);
        self::assertNull($order->deliveryMethodName);
        self::assertSame([], $order->deliveryShares);
    }

    public function testAnUnknownOrderIsNull(): void
    {
        self::assertNull($this->ask(Uuid::v7()->toRfc4122()));
        self::assertNull($this->ask('not-a-uuid'));
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function ask(string $orderId): mixed
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus->dispatch(new GetOrderForInvoice($orderId))->last(HandledStamp::class)?->getResult();
    }
}
