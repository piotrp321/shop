<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice;

use App\Backoffice\Application\Query\GetSystemStatus;
use App\Backoffice\Application\Query\GetSystemStatusHandler;
use App\Backoffice\Application\Query\MessagingHealth;
use App\Backoffice\Infrastructure\MessagingStatisticsAdapter;
use App\Backoffice\Infrastructure\ProbingSystemHealth;
use App\Shared\Infrastructure\Health\Probe\ElasticsearchProbe;
use App\Shared\Infrastructure\Health\Probe\GarageProbe;
use App\Shared\Infrastructure\Health\Probe\ImgproxyProbe;
use App\Shared\Infrastructure\Health\Probe\KeycloakProbe;
use App\Shared\Infrastructure\Health\Probe\MailpitProbe;
use App\Shared\Infrastructure\Health\Probe\PostgresProbe;
use App\Shared\Infrastructure\Health\Probe\RabbitMqProbe;
use App\Shared\Infrastructure\Health\Probe\RedisProbe;
use App\Shared\Infrastructure\Health\ServiceProbe;
use App\Tests\Support\MessengerRows;
use App\Tests\Support\Monotonic;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpClient\HttpClient;

/**
 * How long the system status takes when services hang instead of refusing connections: every probe and the queue
 * request wait together, so the status costs about one limit (1 s), not one per service.
 */
final class SystemStatusTimingTest extends KernelTestCase
{
    /** @var list<resource> */
    private array $listeners = [];

    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            fclose($listener);
        }
        $this->listeners = [];
        parent::tearDown();
    }

    public function testHungServicesCostOneLimitInTotal(): void
    {
        self::bootKernel();
        // One address per service: the client opens at most 6 connections to the same host at a time, which would
        // make the seventh request wait for another one.
        $client = HttpClient::create();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        $messaging = new MessagingStatisticsAdapter($connection, $client, $this->hangingUrl(), 'user', 'secret', 'test', new Clock(), MessengerRows::redeliverTimeouts(self::getContainer()));
        $handler = new GetSystemStatusHandler(
            new ProbingSystemHealth([
                new PostgresProbe($connection),
                new RedisProbe('127.0.0.1', (int) explode(':', $this->hangingAddress())[1]),
                new ElasticsearchProbe($client, $this->hangingUrl()),
                new RabbitMqProbe($client, $this->hangingUrl(), 'user', 'secret'),
                new KeycloakProbe($client, $this->hangingUrl()),
                new GarageProbe($client, $this->hangingUrl()),
                new ImgproxyProbe($client, $this->hangingUrl()),
                new MailpitProbe($client, $this->hangingUrl()),
            ]),
            $messaging,
            new MessagingHealth($messaging, 600),
        );

        $started = Monotonic::seconds();
        $system = $handler(new GetSystemStatus());
        $elapsed = Monotonic::seconds() - $started;

        self::assertNull($system->queues);
        $up = array_map(static fn ($service): bool => $service->up, $system->services);
        self::assertSame(['postgres' => true], array_filter(array_combine(array_map(static fn ($s): string => $s->name, $system->services), $up)));
        self::assertGreaterThan(0.9, $elapsed, 'The hung services should have used up their limit.');
        self::assertLessThan(1.5, $elapsed, 'The probes and the queue request must wait together.');
    }

    public function testAHungRedisDoesNotMakeTheHealthyServicesLookDown(): void
    {
        self::bootKernel();
        $probes = [];
        foreach (['Postgres', 'Elasticsearch', 'RabbitMq', 'Keycloak', 'Garage', 'Imgproxy', 'Mailpit'] as $name) {
            $probe = self::getContainer()->get('test.App\\Shared\\Infrastructure\\Health\\Probe\\'.$name.'Probe');
            self::assertInstanceOf(ServiceProbe::class, $probe);
            $probes[] = $probe;
        }
        array_unshift($probes, new RedisProbe('127.0.0.1', (int) explode(':', $this->hangingAddress())[1]));

        $started = Monotonic::seconds();
        $statuses = (new ProbingSystemHealth($probes))->start()();
        $elapsed = Monotonic::seconds() - $started;

        $byName = [];
        foreach ($statuses as $status) {
            $byName[$status->name] = $status->up;
        }
        ksort($byName);
        self::assertSame(['elasticsearch' => true, 'garage' => true, 'imgproxy' => true, 'keycloak' => true, 'mailpit' => true, 'postgres' => true, 'rabbitmq' => true, 'redis' => false], $byName);
        self::assertLessThan(1.5, $elapsed);
    }

    public function testRedisLatencyIsItsOwnWhileAnotherServiceHangs(): void
    {
        self::bootKernel();
        $redis = self::getContainer()->get('test.App\\Shared\\Infrastructure\\Health\\Probe\\RedisProbe');
        self::assertInstanceOf(ServiceProbe::class, $redis);
        $hanging = new ElasticsearchProbe(HttpClient::create(), $this->hangingUrl());

        $started = Monotonic::seconds();
        $statuses = (new ProbingSystemHealth([$redis, $hanging]))->start()();
        $elapsed = Monotonic::seconds() - $started;

        $byName = [];
        foreach ($statuses as $status) {
            $byName[$status->name] = $status;
        }
        // The hanging service holds the collection for its whole limit, but Redis answered long before.
        self::assertGreaterThan(0.9, $elapsed);
        self::assertTrue($byName['redis']->up);
        self::assertNotNull($byName['redis']->latencyMs);
        self::assertLessThan(200, $byName['redis']->latencyMs);
        self::assertFalse($byName['elasticsearch']->up);
    }

    private function hangingUrl(): string
    {
        return 'http://'.$this->hangingAddress();
    }

    /**
     * A local address that accepts connections and never answers.
     */
    private function hangingAddress(): string
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $error);
        self::assertNotFalse($server, (string) $error);
        $this->listeners[] = $server;
        $address = stream_socket_get_name($server, false);
        self::assertIsString($address);

        return $address;
    }
}
