<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * An entry of the history of the details of an order (docs/features/order-edit/spec.md, E6): when, who and the
 * changed fields, each with its value before and after (null for none). Entries are only appended. The retention of
 * personal data leaves the names of the fields with both values null (E7).
 */
final readonly class OrderDetailsChange
{
    /**
     * @param non-empty-array<string, array{0: ?string, 1: ?string}> $changes the field => [before, after], in the order of OrderDetails::FIELDS
     */
    public function __construct(
        private \DateTimeImmutable $occurredAt,
        private StaffActor $actor,
        private array $changes,
    ) {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function actor(): StaffActor
    {
        return $this->actor;
    }

    /**
     * @return non-empty-array<string, array{0: ?string, 1: ?string}>
     */
    public function changes(): array
    {
        return $this->changes;
    }
}
