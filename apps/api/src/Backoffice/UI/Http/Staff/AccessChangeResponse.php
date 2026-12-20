<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessChange;

final readonly class AccessChangeResponse
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public string $id,
        public string $occurredAt,
        public ?string $actorId,
        public string $actorName,
        public string $action,
        public ?array $before,
        public ?array $after,
    ) {
    }

    public static function of(AccessChange $change): self
    {
        return new self(
            $change->id,
            $change->occurredAt->format(\DATE_RFC3339),
            $change->actorId,
            $change->actorName,
            $change->action,
            $change->before,
            $change->after,
        );
    }
}
