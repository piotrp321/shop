<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\MessagingStatistics;
use App\Backoffice\Application\Port\SystemHealth;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetSystemStatusHandler
{
    /** Services in the order they are reported, whatever the order of the probes. */
    private const array SERVICE_ORDER = ['postgres', 'redis', 'elasticsearch', 'rabbitmq', 'keycloak', 'garage', 'imgproxy', 'mailpit'];

    public function __construct(
        private SystemHealth $health,
        private MessagingStatistics $messaging,
        private MessagingHealth $messagingHealth,
    ) {
    }

    public function __invoke(GetSystemStatus $query): SystemSection
    {
        // The slow requests (the probes and the broker's management API) are sent first and collected together.
        $collectServices = $this->health->start();
        $collectQueues = $this->messaging->startQueues();
        $services = $collectServices();
        $queues = $collectQueues();

        return new SystemSection($this->orderedServices($services), $queues, $this->messagingHealth->check());
    }

    /**
     * @param list<ServiceStatus> $services
     *
     * @return list<ServiceStatus>
     */
    private function orderedServices(array $services): array
    {
        $position = static function (ServiceStatus $service): int {
            $index = array_search($service->name, self::SERVICE_ORDER, true);

            return false === $index ? \count(self::SERVICE_ORDER) : $index;
        };
        usort($services, static fn (ServiceStatus $a, ServiceStatus $b): int => $position($a) <=> $position($b));

        return $services;
    }
}
