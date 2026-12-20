<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\SystemSection;

final readonly class SystemStatusResponse
{
    /**
     * @param list<DashboardServiceResponse>    $services
     * @param list<DashboardQueueResponse>|null $queues
     */
    public function __construct(
        public ?string $release,
        public array $services,
        public ?array $queues,
        public DashboardMessagesResponse $messages,
    ) {
    }

    public static function of(SystemSection $system, ?string $release): self
    {
        return new self(
            $release,
            array_map(DashboardServiceResponse::of(...), $system->services),
            null === $system->queues ? null : array_map(DashboardQueueResponse::of(...), $system->queues),
            DashboardMessagesResponse::of($system->messages),
        );
    }
}
