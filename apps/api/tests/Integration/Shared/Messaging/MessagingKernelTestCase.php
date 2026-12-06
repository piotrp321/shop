<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Messaging;

use App\Shared\Domain\Event\DomainEventPublisher;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Boots the `test_messaging` kernel: the outbox is a Doctrine table in `shop_test` (rolled back after each test
 * by dama), `events` and `notifications` are real RabbitMQ queues on the `test` vhost (not transactional, so emptied
 * before each test; emptying `notifications` also declares it, so it gets the events published by the test).
 */
abstract class MessagingKernelTestCase extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootMessagingKernel();
        $this->drainEvents();
        $this->drain('notifications');
    }

    protected static function bootMessagingKernel(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel(['environment' => 'test_messaging']);
    }

    protected function publisher(): DomainEventPublisher
    {
        $publisher = self::getContainer()->get(DomainEventPublisher::class);
        self::assertInstanceOf(DomainEventPublisher::class, $publisher);

        return $publisher;
    }

    protected function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    protected function transport(string $name): TransportInterface
    {
        $transport = self::getContainer()->get('messenger.transport.'.$name);
        self::assertInstanceOf(TransportInterface::class, $transport);

        return $transport;
    }

    protected function rows(string $queue): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
        self::assertIsInt($count);

        return $count;
    }

    protected function eventsInQueue(): int
    {
        return $this->inQueue('events');
    }

    /**
     * The number of messages waiting in the queue of an AMQP transport.
     */
    protected function inQueue(string $transport): int
    {
        $amqp = $this->transport($transport);
        self::assertInstanceOf(AmqpTransport::class, $amqp);

        return $amqp->getMessageCount();
    }

    /**
     * Waits until the queue of the transport holds the number of messages (a retry comes back after its delay),
     * polling every 20 ms for at most $timeout seconds; the caller asserts the count afterwards.
     */
    protected function awaitEventsInQueue(int $expected, float $timeout = 3.0, string $transport = 'events'): void
    {
        $deadline = Monotonic::seconds() + $timeout;
        while ($this->inQueue($transport) !== $expected && Monotonic::seconds() < $deadline) {
            usleep(20_000);
        }
    }

    /**
     * Takes every message off the `events` queue and acks it.
     *
     * @return list<object>
     */
    protected function drainEvents(): array
    {
        return $this->drain('events');
    }

    /**
     * Takes every message off the queue of the transport and acks it.
     *
     * @return list<object>
     */
    protected function drain(string $transport): array
    {
        $queue = $this->transport($transport);
        $messages = [];
        while ([] !== $envelopes = [...$queue->get()]) {
            foreach ($envelopes as $envelope) {
                $messages[] = $envelope->getMessage();
                $queue->ack($envelope);
            }
        }

        return $messages;
    }

    /**
     * Runs the worker on one transport until it has processed one message, or for at most $timeLimit seconds.
     */
    protected function consume(string $transport, int $timeLimit = 5): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => [$transport], '--limit' => 1, '--time-limit' => $timeLimit, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }
}
