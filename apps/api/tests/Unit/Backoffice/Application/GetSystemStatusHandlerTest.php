<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application;

use App\Backoffice\Application\Query\DatabaseQueues;
use App\Backoffice\Application\Query\FailedMessages;
use App\Backoffice\Application\Query\GetSystemStatus;
use App\Backoffice\Application\Query\GetSystemStatusHandler;
use App\Backoffice\Application\Query\MessagingHealth;
use App\Backoffice\Application\Query\MessagingSection;
use App\Backoffice\Application\Query\QueueStatus;
use App\Backoffice\Application\Query\ServiceStatus;
use App\Backoffice\Application\Query\TransportBacklog;
use App\Backoffice\Application\Query\TransportStatus;
use App\Shared\Domain\BoundedCount;
use PHPUnit\Framework\TestCase;

final class GetSystemStatusHandlerTest extends TestCase
{
    private const array SPEC_ORDER = ['postgres', 'redis', 'elasticsearch', 'rabbitmq', 'keycloak', 'garage', 'imgproxy', 'mailpit'];

    public function testServicesAreInTheOrderOfTheSpecificationWhateverTheOrderOfTheProbes(): void
    {
        $shuffled = ['mailpit', 'redis', 'keycloak', 'postgres', 'imgproxy', 'rabbitmq', 'garage', 'elasticsearch'];
        $health = new RecordingSystemHealth(array_map(
            static fn (string $name): ServiceStatus => new ServiceStatus($name, true, 3),
            $shuffled,
        ));

        $system = $this->handler($health, new FakeMessagingStatistics(0, []))(new GetSystemStatus());

        self::assertSame(self::SPEC_ORDER, array_map(static fn (ServiceStatus $service): string => $service->name, $system->services));
    }

    public function testServiceStateIsPassedThrough(): void
    {
        $health = new RecordingSystemHealth([new ServiceStatus('redis', false, null), new ServiceStatus('postgres', true, 4)]);

        $system = $this->handler($health, new FakeMessagingStatistics(0, []))(new GetSystemStatus());

        self::assertEquals([new ServiceStatus('postgres', true, 4), new ServiceStatus('redis', false, null)], $system->services);
    }

    public function testTheQueuesOfTheBrokerComeFromMessagingStatistics(): void
    {
        $queues = [new QueueStatus('events', 2)];

        $system = $this->handler(new RecordingSystemHealth([]), new FakeMessagingStatistics(0, $queues))(new GetSystemStatus());

        self::assertEquals($queues, $system->queues);
    }

    public function testUnavailableQueueStatisticsGiveNullQueuesAndTheOtherSectionsStay(): void
    {
        $health = new RecordingSystemHealth([new ServiceStatus('postgres', true, 4)]);

        $system = $this->handler($health, new FakeMessagingStatistics(0, null))(new GetSystemStatus());

        self::assertNull($system->queues);
        self::assertCount(1, $system->services);
        self::assertTrue($system->messages->healthy);
    }

    public function testTheMessagesOfTheDatabaseComeFromTheHealthAssessmentOfMessagingStatistics(): void
    {
        $database = new DatabaseQueues(
            new FailedMessages(new BoundedCount(2, false), new \DateTimeImmutable('2026-11-20T10:00:00+00:00')),
            [new TransportBacklog('jobs', new BoundedCount(1, false), 601)],
        );

        $system = $this->handler(new RecordingSystemHealth([]), new FakeMessagingStatistics(0, [], $database))(new GetSystemStatus());

        self::assertEquals(
            new MessagingSection($database->failed, [new TransportStatus('jobs', new BoundedCount(1, false), 601, true)], false),
            $system->messages,
        );
    }

    private function handler(RecordingSystemHealth $health, FakeMessagingStatistics $messaging): GetSystemStatusHandler
    {
        return new GetSystemStatusHandler($health, $messaging, new MessagingHealth($messaging, 600));
    }
}
