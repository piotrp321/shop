<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering;

use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderDetails;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\ChangeTrackingNumber;
use App\Ordering\Application\Command\ExpireUnpaidOrder;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\MarkOrderPaidResult;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\GuestOrderEmailCorrected;
use App\Ordering\Domain\OrderCancelled;
use App\Ordering\Domain\OrderPaid;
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
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The emails about the payment, the shipment, the cancellation and the return on real infrastructure (the
 * `test_messaging` kernel): the command that changes the order → outbox (Postgres) → RabbitMQ (`notifications`, vhost
 * `test`) → SendPaymentReceived, SendOrderShipped, SendOrderCancelled or SendReturnReceived → SMTP of Mailpit. Each test
 * reads Mailpit by an address of its own.
 */
final class SendOrderStatusEmailsFlowTest extends MessagingKernelTestCase
{
    private MailpitInbox $inbox;
    private FixedOrderingClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inbox = new MailpitInbox(\sprintf('status-%s@example.test', bin2hex(random_bytes(6))));
        $this->clock = new FixedOrderingClock(new \DateTimeImmutable('@'.time()));
        self::getContainer()->set(SystemClock::class, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->inbox->clear();
        parent::tearDown();
    }

    public function testAPaidOrderGetsOnePaymentEmailAlsoWhenTheEventIsDeliveredTwice(): void
    {
        $order = $this->place();
        $paid = $this->bus()->dispatch(new MarkOrderPaid($order->orderId, Uuid::v7()->toRfc4122(), 12_300, 'PLN', $this->clock->now))->last(HandledStamp::class)?->getResult();
        self::assertSame(MarkOrderPaidResult::Paid, $paid);
        self::assertSame(4, $this->rows('outbox'), 'OrderPlaced and OrderPaid, each for `events` and for `notifications`');
        $version = $this->version($order->orderId);

        $this->consumeOutboxAndNotifications(6);
        $this->redeliver(new OrderPaid($order->orderId, $this->clock->now));

        $emails = $this->emails('Płatność przyjęta – zamówienie '.$order->number);
        self::assertCount(1, $emails);
        self::assertStringContainsString('Kwota: 123,00 zł', $emails[0]['text']);
        self::assertStringContainsString('Zamówienie przekazujemy do realizacji.', $emails[0]['text']);
        self::assertNotNull(OrderingFixture::notificationSentAt($this->connection(), $order->orderId, 'payment_received'));
        self::assertSame($version, $this->version($order->orderId), 'sending the emails does not change the order');
        self::assertSame(0, $this->rows('failed'));
        self::assertSame(0, $this->inQueue('notifications'));
    }

    public function testACancelledOrderGetsOneCancellationEmailAlsoWhenTheEventIsDeliveredTwice(): void
    {
        $order = $this->place();
        $this->clock->now = $order->paymentDeadline->modify('+5 minutes');
        $this->bus()->dispatch(new Envelope(new ExpireUnpaidOrder($order->orderId), [new ReceivedStamp('scheduled')]));
        self::assertSame('cancelled', $this->connection()->fetchOne('SELECT status FROM ordering_order WHERE id = ?', [$order->orderId]));
        $version = $this->version($order->orderId);

        $this->consumeOutboxAndNotifications(6);
        $this->redeliver(new OrderCancelled($order->orderId, 'payment_timeout', $this->clock->now));

        $emails = $this->emails('Zamówienie '.$order->number.' anulowane');
        self::assertCount(1, $emails);
        self::assertStringContainsString('Nie otrzymaliśmy płatności w terminie, więc anulowaliśmy zamówienie.', $emails[0]['text']);
        self::assertNotNull(OrderingFixture::notificationSentAt($this->connection(), $order->orderId, 'cancelled'));
        self::assertSame($version, $this->version($order->orderId), 'sending the emails does not change the order');
        self::assertSame(0, $this->rows('failed'));
        self::assertSame(0, $this->inQueue('notifications'));
    }

    public function testAShippedOrderGetsOneEmailWithTheAddress(): void
    {
        $order = $this->placeAndPay();
        $this->changeStatus($order->orderId, StaffTransition::Ship, 2, 'Notatka magazynu');

        $this->consumeOutboxAndNotifications(9);
        $this->redeliver(new OrderShipped($order->orderId, $this->clock->now));

        $emails = $this->emails('Zamówienie '.$order->number.' wysłane', 3);
        self::assertCount(1, $emails);
        self::assertStringContainsString("Zamówienie zostało wysłane na adres:\nJan Kowalski\nDługa 1\n00-950 Warszawa", str_replace("\r\n", "\n", $emails[0]['text']), 'SMTP sends the lines with CRLF');
        self::assertStringNotContainsString('Notatka magazynu', $emails[0]['text'], 'the note of staff stays in the panel');
        self::assertNotNull(OrderingFixture::notificationSentAt($this->connection(), $order->orderId, 'shipped'));
        self::assertSame(0, $this->rows('failed'));
    }

    public function testAShippedOrderWithANumberGetsTheMethodTheNumberAndTheLink(): void
    {
        $order = $this->placeAndPay();
        $this->connection()->executeStatement("UPDATE ordering_order SET delivery_tracking_url_template = 'https://tracking.example.com/{numer}' WHERE id = ?", [$order->orderId]);
        $this->changeStatus($order->orderId, StaffTransition::Ship, 2, null, 'JJD0002-4455');

        $this->consumeOutboxAndNotifications(9);

        $emails = $this->emails('Zamówienie '.$order->number.' wysłane', 3);
        self::assertCount(1, $emails);
        $text = str_replace("\r\n", "\n", $emails[0]['text']);
        self::assertStringContainsString("Sposób dostawy: Kurier testowy bez kosztu\nNumer przesyłki: JJD0002-4455\nŚledzenie przesyłki: https://tracking.example.com/JJD0002-4455", $text);
        self::assertStringNotContainsString('Przewoźnik', $text);
        self::assertMatchesRegularExpression('~Status zamówienia, numer przesyłki i historia: http\S+/zamowienie/'.$order->orderId.'#[A-Za-z0-9_-]{43}\n~', $text, 'the guest opens the status page from the e-mail');
        self::assertSame(0, $this->rows('failed'));
    }

    public function testACorrectionOfTheNumberAfterTheShipmentSendsNoEmail(): void
    {
        $order = $this->placeAndPay();
        $this->changeStatus($order->orderId, StaffTransition::Ship, 2, null, 'AAA-1');
        $this->consumeOutboxAndNotifications(9);
        self::assertCount(1, $this->emails('Zamówienie '.$order->number.' wysłane', 3));
        $messages = $this->rows('outbox') + $this->eventsInQueue();

        $this->bus()->dispatch(new ChangeTrackingNumber($order->orderId, 3, 'BBB-2'));

        self::assertSame($messages, $this->rows('outbox') + $this->eventsInQueue(), 'no event');
        self::assertCount(1, $this->emails('Zamówienie '.$order->number.' wysłane', 3), 'the email that went out is not sent again');
    }

    public function testAnOrderCancelledByStaffGetsOneEmailWithoutTheTextAboutThePayment(): void
    {
        $order = $this->placeAndPay();
        $this->changeStatus($order->orderId, StaffTransition::Cancel, 2, 'Brak towaru');

        $this->consumeOutboxAndNotifications(9);
        $this->redeliver(new OrderCancelled($order->orderId, 'staff', $this->clock->now));

        $emails = $this->emails('Zamówienie '.$order->number.' anulowane', 3);
        self::assertCount(1, $emails);
        self::assertStringContainsString('Anulowaliśmy Twoje zamówienie. Zwrócimy płatność.', $emails[0]['text']);
        self::assertStringNotContainsString('Nie otrzymaliśmy płatności', $emails[0]['text']);
        self::assertSame(0, $this->rows('failed'));
    }

    public function testAReturnedOrderGetsOneEmail(): void
    {
        $order = $this->placeAndPay();
        $this->changeStatus($order->orderId, StaffTransition::Ship, 2, null);
        $this->changeStatus($order->orderId, StaffTransition::Return, 3, 'Paczka wróciła');

        $this->consumeOutboxAndNotifications(12);
        $this->redeliver(new OrderReturned($order->orderId, $this->returnIdOf($order->orderId), $this->clock->now));

        $emails = $this->emails('Zamówienie '.$order->number.' wróciło do nas', 4);
        self::assertCount(1, $emails);
        self::assertStringContainsString('Zamówienie '.$order->number.' wróciło do nas. Zwrócimy płatność.', $emails[0]['text']);
        self::assertNotNull($this->connection()->fetchOne("SELECT sent_at FROM ordering_order_return_notification WHERE return_id = ? AND kind = 'return_received'", [$this->returnIdOf($order->orderId)]), 'the email of a return is keyed by the return');
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * E10: each correction of the address of a paid guest order sends the current link once, to the corrected address;
     * the old address gets nothing and the link of the first correction no longer opens the order after the second.
     */
    public function testEachCorrectionOfTheAddressOfAGuestOrderSendsTheCurrentLinkToTheNewAddressOnly(): void
    {
        $order = $this->placeAndPay();
        $this->consumeOutboxAndNotifications(6);
        $first = new MailpitInbox(\sprintf('link1-%s@example.test', bin2hex(random_bytes(6))));
        $second = new MailpitInbox(\sprintf('link2-%s@example.test', bin2hex(random_bytes(6))));
        $subject = 'Link do zamówienia '.$order->number;

        try {
            $this->correctEmail($order->orderId, 2, $first->recipient);
            $this->consumeOutboxAndNotifications(3);
            $firstLink = $this->linkIn($first, $subject);
            $this->redeliver(new GuestOrderEmailCorrected($order->orderId, 0, $this->clock->now));
            $this->correctEmail($order->orderId, 3, $second->recipient);
            $this->consumeOutboxAndNotifications(3);
            $secondLink = $this->linkIn($second, $subject);

            self::assertSame($order->orderId.'#'.$this->tokenOf($order->orderId), $secondLink, 'the link carries the current token');
            self::assertNotSame($firstLink, $secondLink);
            self::assertCount(1, $first->awaitMessages(2), 'the first address got its link once and nothing after the second correction');
            self::assertSame([], $this->emails($subject), 'the address of the placement gets no link');
            self::assertSame(0, $this->rows('failed'));
        } finally {
            $first->clear();
            $second->clear();
        }
    }

    private function correctEmail(string $orderId, int $version, string $email): void
    {
        $this->bus()->dispatch(new ChangeOrderDetails($orderId, $version, $email, 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', null, null, 'kc-staff-1', 'anna'));
    }

    /**
     * @return string the order id and the token of the one link email in the inbox
     */
    private function linkIn(MailpitInbox $inbox, string $subject): string
    {
        $emails = array_values(array_filter($inbox->awaitMessages(1), static fn (array $message): bool => $message['subject'] === $subject));
        self::assertCount(1, $emails);
        self::assertSame(1, preg_match('~/zamowienie/(\S+#[A-Za-z0-9_-]{43})\s~', $emails[0]['text'], $match));

        return $match[1];
    }

    private function tokenOf(string $orderId): string
    {
        $token = $this->connection()->fetchOne('SELECT access_token FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsString($token);

        return $token;
    }

    private function placeAndPay(): OrderView
    {
        $order = $this->place();
        $paid = $this->bus()->dispatch(new MarkOrderPaid($order->orderId, Uuid::v7()->toRfc4122(), 12_300, 'PLN', $this->clock->now))->last(HandledStamp::class)?->getResult();
        self::assertSame(MarkOrderPaidResult::Paid, $paid);

        return $order;
    }

    private function changeStatus(string $orderId, StaffTransition $transition, int $version, ?string $note, ?string $trackingNumber = null): void
    {
        $this->bus()->dispatch(new ChangeOrderStatus($orderId, $transition, $version, $note, 'kc-staff-1', 'anna', $trackingNumber, StaffTransition::Ship === $transition ? PickingPlans::of(self::getContainer(), $orderId) : []));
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

    /**
     * @return list<array{subject: string, from: string, to: list<string>, text: string}>
     */
    private function emails(string $subject, int $expected = 2): array
    {
        // The confirmation of the placement, the payment email when paid, and the email under test.
        $messages = $this->inbox->awaitMessages($expected);

        return array_values(array_filter($messages, static fn (array $message): bool => $message['subject'] === $subject));
    }

    private function version(string $orderId): int
    {
        $version = $this->connection()->fetchOne('SELECT version FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsInt($version);

        return $version;
    }

    private function place(): OrderView
    {
        $db = $this->connection();
        [$variant] = OrderingFixture::variant($db, 10_000, 5);
        $cart = CartFixture::cart($db, expiresAt: '+3 days', lines: [[$variant, 1]]);

        $result = $this->bus()->dispatch(new PlaceOrder(CartReference::guest($cart), $this->inbox->recipient, 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($db), 12_300, OrderingFixture::expectedOfCart($db, $cart), 'key-'.$cart))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PlacedOrder::class, $result);

        return $result->order;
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

    private function returnIdOf(string $orderId): string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ?', [$orderId]);
        \assert(\is_string($id));

        return $id;
    }
}
