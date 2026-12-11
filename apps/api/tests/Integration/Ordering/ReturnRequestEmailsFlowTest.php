<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering;

use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\MarkOrderPaidResult;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\Command\RejectReturnRequest;
use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Command\SubmitReturnRequest;
use App\Ordering\Application\OrderAccess;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\ReturnRequestRejected;
use App\Ordering\Domain\ReturnRequestSubmitted;
use App\Ordering\Domain\StaffTransition;
use App\Ordering\Infrastructure\SystemClock;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\Mail\MailpitInbox;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use App\Tests\Support\PickingPlans;
use App\Tests\Unit\Ordering\FixedOrderingClock;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The emails of a return request (docs/features/post-sale/spec.md, D9) on real infrastructure (the `test_messaging`
 * kernel): SubmitReturnRequest or RejectReturnRequest → outbox (Postgres) → RabbitMQ (`notifications`, vhost `test`) →
 * SendReturnRequestReceived or SendReturnRequestRejected → SMTP of Mailpit, once per request, also when the broker hands
 * the event over again. Each test reads Mailpit by an address of its own.
 */
final class ReturnRequestEmailsFlowTest extends MessagingKernelTestCase
{
    private MailpitInbox $inbox;
    private FixedOrderingClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inbox = new MailpitInbox(\sprintf('request-%s@example.test', bin2hex(random_bytes(6))));
        $this->clock = new FixedOrderingClock(new \DateTimeImmutable('@'.time()));
        self::getContainer()->set(SystemClock::class, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->inbox->clear();
        parent::tearDown();
    }

    public function testEachRequestGetsOneEmailOfItsReceiptAndARejectedOneOneEmailWithTheReason(): void
    {
        [$order, $variant] = $this->delivered();
        $first = $this->submit($order, $variant, 'withdrawal', null);
        $second = $this->submit($order, $variant, 'complaint', 'Ekran pękł po tygodniu');
        $this->bus()->dispatch(new RejectReturnRequest($second, 1, 'Uszkodzenie mechaniczne', 'kc-staff-1', 'anna'));

        // Submitted ×2, rejected, with their copies in notifications.
        $this->consumeOutboxAndNotifications(20);
        $this->redeliver(new ReturnRequestSubmitted($order->orderId, $first, $this->clock->now));
        $this->redeliver(new ReturnRequestRejected($order->orderId, $second, $this->clock->now));

        // The confirmation of the placement, the payment, the invoice and the shipment (the delivery is silent), then the three under test.
        $messages = $this->inbox->awaitMessages(7);
        $received = $this->subjects($messages, 'Otrzymaliśmy zgłoszenie '.$order->number.'/1');
        self::assertCount(1, $received);
        self::assertStringContainsString('Otrzymaliśmy zgłoszenie '.$order->number.'/1 (zwrot) do zamówienia '.$order->number.':', $received[0]['text']);
        self::assertStringContainsString('× 1', $received[0]['text']);
        self::assertCount(1, $this->subjects($messages, 'Otrzymaliśmy zgłoszenie '.$order->number.'/2'), 'each request has an email of its own');
        $rejected = $this->subjects($messages, 'Zgłoszenie '.$order->number.'/2 zostało odrzucone');
        self::assertCount(1, $rejected);
        self::assertStringContainsString('Zgłoszenie '.$order->number.'/2 (reklamacja) do zamówienia '.$order->number.' zostało odrzucone.', $rejected[0]['text']);
        self::assertStringContainsString('Powód: Uszkodzenie mechaniczne', $rejected[0]['text']);
        self::assertSame(7, $this->inbox->count(), 'no email twice: '.implode(' | ', array_column($this->inbox->messages(), 'subject')));
        self::assertSame(3, $this->connection()->fetchOne('SELECT count(*) FROM ordering_return_request_notification WHERE request_id IN (?, ?) AND sent_at IS NOT NULL', [$first, $second]));
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * @return array{OrderView, string} a guest order of two pieces, paid, shipped and delivered, and its variant
     */
    private function delivered(): array
    {
        $db = $this->connection();
        [$variant] = OrderingFixture::variant($db, 10_000, 5);
        $cart = CartFixture::cart($db, expiresAt: '+3 days', lines: [[$variant, 2]]);
        $placed = $this->bus()->dispatch(new PlaceOrder(CartReference::guest($cart), $this->inbox->recipient, 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($db), 24_600, OrderingFixture::expectedOfCart($db, $cart), 'key-'.$cart))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PlacedOrder::class, $placed);
        $order = $placed->order;
        $paid = $this->bus()->dispatch(new MarkOrderPaid($order->orderId, Uuid::v7()->toRfc4122(), 24_600, 'PLN', $this->clock->now))->last(HandledStamp::class)?->getResult();
        self::assertSame(MarkOrderPaidResult::Paid, $paid);
        $this->bus()->dispatch(new ChangeOrderStatus($order->orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of(self::getContainer(), $order->orderId)));
        $this->bus()->dispatch(new ChangeOrderStatus($order->orderId, StaffTransition::Deliver, 3, null, 'kc-staff-1', 'anna', null, []));

        return [$order, $variant];
    }

    private function submit(OrderView $order, string $variant, string $kind, ?string $description): string
    {
        $token = $this->connection()->fetchOne('SELECT access_token FROM ordering_order WHERE id = ?', [$order->orderId]);
        self::assertIsString($token);
        $key = Uuid::v4()->toRfc4122();
        $this->bus()->dispatch(new SubmitReturnRequest($order->orderId, OrderAccess::guest($token), $key, $kind, 'complaint' === $kind ? 'damaged' : null, $description, [new ReturnLine($variant, 1)]));
        $id = $this->connection()->fetchOne('SELECT id FROM ordering_return_request WHERE order_id = ? AND idempotency_key = ?', [$order->orderId, $key]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param list<array{subject: string, from: string, to: list<string>, text: string}> $messages
     *
     * @return list<array{subject: string, from: string, to: list<string>, text: string}>
     */
    private function subjects(array $messages, string $subject): array
    {
        return array_values(array_filter($messages, static fn (array $message): bool => $message['subject'] === $subject));
    }

    /**
     * At-least-once delivery: the broker hands the same event over again, after the first one was handled.
     */
    private function redeliver(object $event): void
    {
        $this->transport('notifications')->send(new Envelope($event, [new BusNameStamp('event.bus')]));
        $this->consume('notifications');
        // A failed handler would put the message back through the retry delay (2 ms ±10 %), so wait it out.
        usleep(300_000);
    }

    private function consumeOutboxAndNotifications(int $messages): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => ['outbox', 'notifications'], '--limit' => $messages, '--time-limit' => 10, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
