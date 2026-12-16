<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\OrderDetailsChange;

/**
 * An entry of the history of the details of an order for the panel (docs/features/order-edit/spec.md, E6): the
 * changed fields in the order of OrderDetails::FIELDS, each with its value before and after (null for none; both null
 * after the retention of personal data).
 */
final readonly class OrderDetailsChangeView
{
    /**
     * @param list<array{field: string, before: ?string, after: ?string}> $changes
     */
    public function __construct(
        public \DateTimeImmutable $occurredAt,
        public string $staffId,
        public string $staffUsername,
        public array $changes,
    ) {
    }

    public static function of(OrderDetailsChange $change): self
    {
        $changes = [];
        foreach ($change->changes() as $field => [$before, $after]) {
            $changes[] = ['field' => $field, 'before' => $before, 'after' => $after];
        }

        return new self($change->occurredAt(), $change->actor()->staffId(), $change->actor()->username(), $changes);
    }
}
