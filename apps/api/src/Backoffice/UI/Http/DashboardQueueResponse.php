<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\QueueStatus;

final readonly class DashboardQueueResponse
{
    public function __construct(
        public string $name,
        public int $messages,
    ) {
    }

    public static function of(QueueStatus $queue): self
    {
        return new self($queue->name, $queue->messages);
    }
}
