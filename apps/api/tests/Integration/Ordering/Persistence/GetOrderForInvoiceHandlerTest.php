<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Query\GetOrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoiceBilling;
use App\Ordering\Application\Query\OrderForInvoiceDeliveryShare;
use App\Ordering\Application\Query\OrderForInvoiceLine;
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
        self::assertEquals([new OrderForInvoiceLine('Kubek', 'Standard', 1, 1_230, 2_300, 0, 1_230, 0, 0)], $order->lines);
        self::assertSame('Kurier testowy', $order->deliveryMethodName);
        self::assertEquals([new OrderForInvoiceDeliveryShare(2_300, 1_999)], $order->deliveryShares);
        self::assertSame([3_229, 'PLN'], [$order->totalGross, $order->currency]);
        self::assertFalse($order->deliveryReturned);
        self::assertNull($order->refundGross);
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
