<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\FailedMessages;

final readonly class DashboardFailedMessagesResponse
{
    public function __construct(
        public int $count,
        public bool $capped,
        public ?string $oldestAt,
    ) {
    }

    public static function of(FailedMessages $failed): self
    {
        return new self($failed->count->value, $failed->count->capped, $failed->oldestAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }
}
