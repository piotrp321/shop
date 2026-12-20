<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\ServiceStatus;

final readonly class DashboardServiceResponse
{
    public function __construct(
        public string $name,
        public string $status,
        public ?int $latencyMs,
    ) {
    }

    public static function of(ServiceStatus $service): self
    {
        return new self($service->name, $service->up ? 'up' : 'down', $service->latencyMs);
    }
}
