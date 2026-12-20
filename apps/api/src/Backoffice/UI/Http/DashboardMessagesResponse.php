<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\MessagingSection;

final readonly class DashboardMessagesResponse
{
    /**
     * @param list<DashboardTransportResponse> $transports
     */
    public function __construct(
        public bool $healthy,
        public DashboardFailedMessagesResponse $failed,
        public array $transports,
    ) {
    }

    public static function of(MessagingSection $messages): self
    {
        return new self(
            $messages->healthy,
            DashboardFailedMessagesResponse::of($messages->failed),
            array_map(DashboardTransportResponse::of(...), $messages->transports),
        );
    }
}
