<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering;

use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\OrderConfirmationText;
use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderPlaced;
use App\Ordering\Infrastructure\Mail\SymfonyOrderConfirmationMailer;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalOrderNotifications;
use App\Ordering\Infrastructure\SystemClock;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\Mail\MailpitInbox;
use App\Tests\Integration\Ordering\Mail\ToggleableOrderConfirmationMailer;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use App\Tests\Support\Monotonic;
use App\Tests\Unit\Ordering\FixedOrderingClock;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The confirmation email on real infrastructure (the `test_messaging` kernel): PlaceOrder → outbox (Postgres) →
 * RabbitMQ (`notifications`, vhost `test`) → SendOrderConfirmation → SMTP of Mailpit. The test consumes the
 * transports in its own process, so it does not depend on the worker of the stack, and reads Mailpit by an address
 * of its own.
 */
final class SendOrderConfirmationFlowTest extends MessagingKernelTestCase
{
    private const string FROM = 'Worf <zamowienia@worf.localhost>';

    private MailpitInbox $inbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inbox = new MailpitInbox(\sprintf('flow-%s@example.test', bin2hex(random_bytes(6))));
    }

    protected function tearDown(): void
    {
        $this->inbox->clear();
        parent::tearDown();
    }

    public function testAPlacedOrderGetsOneEmailThroughTheOutboxRabbitMqAndTheWorker(): void
    {
        $order = $this->place();

        $this->consumeOutboxAndNotifications();

        $messages = $this->inbox->awaitMessages(1);
        self::assertCount(1, $messages);
        self::assertSame('Potwierdzenie zamówienia '.$order->number, $messages[0]['subject']);
        self::assertStringContainsString($order->number, $messages[0]['text']);
        self::assertStringContainsString('Suma brutto: 123,00 zł', $messages[0]['text']);
        self::assertNotNull($this->confirmationSentAt($order->orderId));
        self::assertSame(0, $this->rows('outbox'));
        self::assertSame(0, $this->rows('failed'));
        self::assertSame(0, $this->inQueue('notifications'));
    }

    public function testTheEmailLeavesFromItsOwnQueueWhileTheEventsQueueWaits(): void
    {
        $this->place();
        $this->consume('outbox');
        $this->consume('outbox');

        // A backlog of `events` (a refresh of products, a purge) never holds the email up: the event is in each queue.
        $this->consume('notifications');

        self::assertCount(1, $this->inbox->awaitMessages(1));
        self::assertSame(0, $this->inQueue('notifications'));
        self::assertSame(1, $this->eventsInQueue(), 'the copy for the catalog and stock subscribers still waits');
    }

    public function testAnEventThatReachesOnlyEventsStillSendsItsEmail(): void
    {
        // An event written before the split (one row of the outbox, target `events`), in a retry delay queue of
        // `events` or retried from `failed` with `events` as its receiver reaches no `notifications` queue.
        $order = $this->place();
        $this->drain('notifications');
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");
        $this->transport('events')->send(new Envelope(
            new OrderPlaced($order->orderId, new \DateTimeImmutable()),
            [new BusNameStamp('event.bus')],
        ));

        $this->consume('events');

        self::assertCount(1, $this->inbox->awaitMessages(1));
        self::assertNotNull($this->confirmationSentAt($order->orderId));
    }

    public function testBothCopiesOfAnEventGiveOneEmail(): void
    {
        $order = $this->place();
        $this->consumeOutboxAndNotifications();

        // The copy in `events` comes later (behind a backlog) and finds the email sent.
        $this->consume('events');

        usleep(300_000);
        self::assertCount(1, $this->inbox->awaitMessages(1));
        self::assertNotNull($this->confirmationSentAt($order->orderId));
        self::assertSame(0, $this->eventsInQueue());
        self::assertSame(0, $this->rows('failed'));
    }

    public function testTheSameEventDeliveredTwiceInARowGivesOneEmail(): void
    {
        $order = $this->place();
        $this->consumeOutboxAndNotifications();
        // At-least-once delivery: the broker hands the same event over again.
        $this->transport('notifications')->send(new Envelope(
            new OrderPlaced($order->orderId, new \DateTimeImmutable()),
            [new BusNameStamp('event.bus')],
        ));

        $this->consume('notifications');

        // A failed handler would put the message back through the retry delay (2 ms ±10 %), so wait it out.
        usleep(300_000);
        self::assertCount(1, $this->inbox->awaitMessages(1));
        self::assertSame(0, $this->inQueue('notifications'));
        self::assertSame(0, $this->rows('failed'));
    }

    public function testASmtpFailureIsRetriedAndOneEmailArrivesOnceSmtpIsBack(): void
    {
        $mailer = $this->smtpSwitch();
        $order = $this->place();

        $this->consumeOutboxAndNotifications();

        self::assertSame(1, $mailer->failedAttempts);
        self::assertSame(0, $this->inbox->count());
        self::assertNull($this->confirmationSentAt($order->orderId));
        self::assertSame(0, $this->rows('failed'), 'the first failure is a retry, not a failure of the message');

        $mailer->up = true;
        $this->consume('notifications', 10);

        self::assertSame(1, $mailer->failedAttempts);
        self::assertCount(1, $this->inbox->awaitMessages(1));
        self::assertNotNull($this->confirmationSentAt($order->orderId));
        self::assertSame(0, $this->rows('failed'));
        self::assertSame(0, $this->inQueue('notifications'));
    }

    public function testAfterTheRetriesAreSpentTheMessageIsInFailedAndTheOrderIsUnmarked(): void
    {
        $mailer = $this->smtpSwitch();
        $order = $this->place();

        $this->consumeOutboxAndNotifications();
        // `notifications` retries ten times, 2 ms apart at first and growing threefold (1 s in production).
        for ($retry = 1; $retry <= 10; ++$retry) {
            $this->consume('notifications', 20);
        }

        self::assertSame(11, $mailer->failedAttempts);
        self::assertSame(1, $this->rows('failed'));
        self::assertSame(0, $this->inQueue('notifications'));
        self::assertSame(0, $this->inbox->count());
        self::assertNull($this->confirmationSentAt($order->orderId));
        self::assertSame(
            [null],
            $this->connection()->fetchFirstColumn("SELECT claimed_until FROM ordering_order_notification WHERE order_id = ? AND kind = 'confirmation'", [$order->orderId]),
            'every failed attempt released its claim',
        );
    }

    public function testAHeldClaimComesBackAfterTheLeaseAndEndsWithOneEmail(): void
    {
        $clock = new FixedOrderingClock(new \DateTimeImmutable('@'.time()));
        self::getContainer()->set(SystemClock::class, $clock);
        $order = $this->place();
        // Another handler claimed the sending of the confirmation and died before it marked the email sent; its lease
        // ends in 1 second.
        new DbalOrderNotifications($this->connection())->claim(OrderId::fromString($order->orderId), NotificationKind::Confirmation, $clock->now->modify('-5 minutes')->modify('+1 second'));

        $this->consumeOutboxAndNotifications();

        self::assertSame(0, $this->inbox->count(), 'the claim of the other handler holds the sending');
        self::assertNull($this->confirmationSentAt($order->orderId));
        self::assertSame(0, $this->rows('failed'));

        // The message comes back one second after the end of the lease, 2 seconds after the first attempt.
        $clock->now = $clock->now->modify('+2 seconds');
        $start = Monotonic::seconds();
        $this->consume('notifications', 15);

        self::assertGreaterThanOrEqual(1.5, Monotonic::seconds() - $start, 'the retry waited for the end of the lease');
        self::assertCount(1, $this->inbox->awaitMessages(1));
        self::assertEquals($clock->now, $this->confirmationSentAt($order->orderId));
        self::assertSame(0, $this->rows('failed'));
        self::assertSame(0, $this->inQueue('notifications'));
    }

    /**
     * The mailer of the handler: "down" is the adapter on an SMTP server nobody listens on, "up" the adapter of the
     * container (Mailpit). Starts down.
     */
    private function smtpSwitch(): ToggleableOrderConfirmationMailer
    {
        $down = new SymfonyOrderConfirmationMailer(new Mailer(Transport::fromDsn('smtp://127.0.0.1:1')), new OrderConfirmationText(), self::FROM);
        $mailer = new ToggleableOrderConfirmationMailer($down, $this->adapter());
        self::getContainer()->set(SymfonyOrderConfirmationMailer::class, $mailer);

        return $mailer;
    }

    private function adapter(): SymfonyOrderConfirmationMailer
    {
        $mailer = self::getContainer()->get('mailer.mailer');
        self::assertInstanceOf(MailerInterface::class, $mailer);

        return new SymfonyOrderConfirmationMailer($mailer, new OrderConfirmationText(), self::FROM);
    }

    private function place(): OrderView
    {
        $db = $this->connection();
        [$variant] = OrderingFixture::variant($db, 10_000, 5);
        $cart = CartFixture::cart($db, expiresAt: '+3 days', lines: [[$variant, 1]]);
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $result = $bus->dispatch(new PlaceOrder(CartReference::guest($cart), $this->inbox->recipient, 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($db), 12_300, OrderingFixture::expectedOfCart($db, $cart), 'key-'.$cart))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PlacedOrder::class, $result);
        self::assertSame(2, $this->rows('outbox'), 'OrderPlaced for `events` and for `notifications`');

        return $result->order;
    }

    private function confirmationSentAt(string $orderId): ?\DateTimeImmutable
    {
        return OrderingFixture::notificationSentAt($this->connection(), $orderId, 'confirmation');
    }

    private function consumeOutboxAndNotifications(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => ['outbox', 'notifications'], '--limit' => 3, '--time-limit' => 10, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }
}
