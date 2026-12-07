<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messaging;

use App\Ordering\Domain\OrderCancelled;
use App\Payment\Application\Command\StartedPayment;
use App\Payment\Application\Command\StartPayment;
use App\Payment\Application\PaymentAccess;
use App\PaymentSimulator\DecideTransaction;
use App\PaymentSimulator\Provider;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Integration\Payment\PaymentFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The workers of the commands in Postgres of infra/docker-compose.yml and of the chart (`worker-payments`:
 * payment_simulator, `worker-scheduled`: scheduled promotions, `worker-jobs`: jobs), which read only Postgres. Spec:
 * docs/features/async-reliability/spec.md, W1, criterion 1; docs/features/csv-transfer/spec.md, W1.
 *
 * The test runs them with the address of RabbitMQ on a closed port (a refused connection at once): the commands are
 * handled as without an outage, and the worker of the events, which needs the broker, fails.
 */
final class CommandWorkerTest extends MessagingKernelTestCase
{
    /** The transports of each worker of the commands, as in compose and the chart. */
    private const array WORKERS = [['payment_simulator'], ['scheduled', 'promotions'], ['jobs']];

    private ?string $rabbitMqHost = null;
    private bool $brokerBroken = false;

    protected function tearDown(): void
    {
        $this->restoreBroker();
        parent::tearDown();
    }

    public function testTheCommandsAreHandledWhileRabbitMqIsUnreachable(): void
    {
        $this->breakBroker();
        [$expired, $expiredVariant] = $this->orderWithExpiredPaymentWindow();
        [$paying] = $this->orderPaidAtTheProvider();
        self::assertSame(2, $this->rows('scheduled'));
        self::assertSame(1, $this->rows('payment_simulator'));
        self::assertSame([10, 1], OrderingFixture::stock($this->connection(), $expiredVariant));

        self::assertSame(0, $this->runWorker(self::WORKERS[0]));
        self::assertSame(0, $this->runWorker(self::WORKERS[1]));
        self::assertSame(0, $this->runWorker(self::WORKERS[2], timeLimit: 1), 'an empty queue');

        self::assertSame('cancelled', $this->orderStatus($expired));
        self::assertSame('released', $this->connection()->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$expired]));
        self::assertSame([10, 0], OrderingFixture::stock($this->connection(), $expiredVariant));
        self::assertSame(2, $this->outboxEvents(OrderCancelled::class, $expired), 'one OrderCancelled, a row for `events` and one for `notifications`');
        self::assertSame('paid', $this->orderStatus($paying));
        self::assertSame(0, $this->rows('payment_simulator'), 'DeliverSimulatedWebhook was handled');
        self::assertSame(0, $this->rows('failed'));
    }

    public function testTheWorkerOfTheEventsFailsWhileRabbitMqIsUnreachable(): void
    {
        $this->breakBroker();

        try {
            $exit = $this->runWorker(['outbox', 'events']);
        } catch (\Throwable $failure) {
            self::assertStringContainsString('AMQP', $failure->getMessage());

            return;
        }

        self::assertNotSame(0, $exit);
    }

    /**
     * An order whose payment window and the 5 minutes of the cancellation have passed, with the cancellation due.
     *
     * @return array{string, string} the order and its variant
     */
    private function orderWithExpiredPaymentWindow(): array
    {
        [$placement, $variant] = PaymentFixture::placement($this->connection());
        $this->bus()->dispatch($placement);
        $orderId = $this->connection()->fetchOne('SELECT id FROM ordering_order ORDER BY placed_at DESC, id DESC LIMIT 1');
        self::assertIsString($orderId);
        $this->expireWindow($orderId);

        return [$orderId, $variant];
    }

    /**
     * A guest order, a payment started at the simulator and paid there by the customer (its webhook waits in
     * `payment_simulator`).
     *
     * @return array{string, string} the order and the transaction of the simulator
     */
    private function orderPaidAtTheProvider(): array
    {
        [$placement] = PaymentFixture::placement($this->connection());
        $order = PaymentFixture::placed($this->bus()->dispatch($placement)->last(HandledStamp::class)?->getResult())->order;
        self::assertNotNull($order->accessToken);
        $started = $this->bus()->dispatch(new StartPayment($order->orderId, PaymentAccess::guest($order->accessToken), Provider::DemoTransfer->value, 'worker-'.$order->orderId))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StartedPayment::class, $started);
        $transaction = $this->connection()->fetchOne('SELECT provider_payment_id FROM payment_payment WHERE id = ?', [$started->payment->paymentId]);
        self::assertIsString($transaction);
        $this->bus()->dispatch(new DecideTransaction($transaction, Provider::DemoTransfer, true));

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear(); // the expiry of the other order is SQL: forget the entities loaded before it

        return [$order->orderId, $transaction];
    }

    /**
     * The payment deadline 6 minutes ago (the cancellation is due 5 minutes after it) and the delayed message ready.
     */
    private function expireWindow(string $orderId): void
    {
        $this->connection()->executeStatement("UPDATE ordering_order SET payment_deadline = now() - interval '6 minutes' WHERE id = ?", [$orderId]);
        $this->connection()->executeStatement(
            "UPDATE messenger_messages SET available_at = (now() AT TIME ZONE 'UTC') - interval '1 second' WHERE queue_name = 'scheduled' AND position(? IN body) > 0",
            [$orderId],
        );
    }

    /**
     * One `messenger:consume` process with the transports in the given order, ending after $limit messages or
     * $timeLimit seconds.
     *
     * @param list<string> $transports
     */
    private function runWorker(string|array $transports, int $limit = 1, int $timeLimit = 10): int
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));

        return $tester->execute(['receivers' => (array) $transports, '--limit' => $limit, '--time-limit' => $timeLimit, '--sleep' => 0.05]);
    }

    private function orderStatus(string $orderId): string
    {
        $status = $this->connection()->fetchOne('SELECT status FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsString($status);

        return $status;
    }

    private function outboxEvents(string $event, string $orderId): int
    {
        return OrderingFixture::count(
            $this->connection(),
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox' AND position(? IN body) > 0 AND position(? IN body) > 0",
            // The body escapes the backslashes of the class name.
            [addslashes($event), $orderId],
        );
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /**
     * The address of RabbitMQ on a closed port of this host, in a freshly booted kernel.
     */
    private function breakBroker(): void
    {
        $host = $_SERVER['RABBITMQ_HOST'] ?? null;
        $this->rabbitMqHost = \is_string($host) ? $host : null;
        $this->brokerBroken = true;
        $_SERVER['RABBITMQ_HOST'] = $_ENV['RABBITMQ_HOST'] = '127.0.0.1';
        self::bootMessagingKernel();
    }

    private function restoreBroker(): void
    {
        if (!$this->brokerBroken) {
            return;
        }
        if (null === $this->rabbitMqHost) {
            unset($_SERVER['RABBITMQ_HOST'], $_ENV['RABBITMQ_HOST']);
        } else {
            $_SERVER['RABBITMQ_HOST'] = $_ENV['RABBITMQ_HOST'] = $this->rabbitMqHost;
        }
        $this->brokerBroken = false;
        self::bootMessagingKernel();
    }
}
