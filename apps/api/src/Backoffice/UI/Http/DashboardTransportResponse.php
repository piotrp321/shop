<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\TransportStatus;

final readonly class DashboardTransportResponse
{
    public function __construct(
        public string $name,
        public int $ready,
        public bool $capped,
        public ?int $oldestReadyAgeSeconds,
        public bool $stalled,
    ) {
    }

    public static function of(TransportStatus $transport): self
    {
        return new self($transport->name, $transport->ready->value, $transport->ready->capped, $transport->oldestReadyAgeSeconds, $transport->stalled);
    }
}
