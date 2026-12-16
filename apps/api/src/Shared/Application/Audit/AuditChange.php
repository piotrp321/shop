<?php

declare(strict_types=1);

namespace App\Shared\Application\Audit;

/**
 * One operation for the audit trail (docs/features/audit-log/spec.md, "Wpis"): the resource, what happened and the
 * values of the audit fields of the resource (AuditResource) before and after, never a serialized entity. A field of a
 * customer's personal data is written as a marker of a change, never with its value.
 */
final readonly class AuditChange
{
    public const string CREATED = 'created';
    public const string UPDATED = 'updated';
    public const string DELETED = 'deleted';

    /** The value written in place of a customer's personal data. */
    public const array PERSONAL_MARKER = ['changed' => true];

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param array<string, mixed>|null $summary    the counts of a bulk operation
     * @param string|null               $permission the permission the operation needed, when not the one of the route
     */
    private function __construct(
        public AuditResource $resource,
        public string $resourceId,
        public ?string $resourceLabel,
        public string $action,
        public ?array $before,
        public ?array $after,
        public ?array $summary,
        public ?string $permission,
        public ?AuditActor $actor,
    ) {
        if (1 !== preg_match('/^[a-z][a-z_]{0,31}$/', $action)) {
            throw new \LogicException(\sprintf('The audit action "%s" is not a lowercase name of up to 32 characters.', $action));
        }
        $resource->assertFields($before);
        $resource->assertFields($after);
    }

    /**
     * @param array<string, mixed> $after
     */
    public static function created(AuditResource $resource, string $resourceId, ?string $label, array $after): self
    {
        return new self($resource, $resourceId, $label, self::CREATED, null, $after, null, null, null);
    }

    /**
     * Only the fields whose value changed are kept, on both sides.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function updated(AuditResource $resource, string $resourceId, ?string $label, array $before, array $after): self
    {
        [$before, $after] = self::difference($before, $after);

        return new self($resource, $resourceId, $label, self::UPDATED, $before, $after, null, null, null);
    }

    /**
     * @param array<string, mixed> $before
     */
    public static function deleted(AuditResource $resource, string $resourceId, ?string $label, array $before): self
    {
        return new self($resource, $resourceId, $label, self::DELETED, $before, null, null, null, null);
    }

    /**
     * An operation of the domain (published, status changed, approved…), with the fields as given (no difference).
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function action(AuditResource $resource, string $resourceId, ?string $label, string $action, ?array $before = null, ?array $after = null): self
    {
        return new self($resource, $resourceId, $label, $action, $before, $after, null, null, null);
    }

    /**
     * An update whose values are all the same before and after: no entry, the operation changed nothing (AuditTrail::noChange()).
     */
    public function changesNothing(): bool
    {
        return self::UPDATED === $this->action && [] === ($this->before ?? []) && [] === ($this->after ?? []) && null === $this->summary;
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function withSummary(array $summary): self
    {
        return new self($this->resource, $this->resourceId, $this->resourceLabel, $this->action, $this->before, $this->after, $summary, $this->permission, $this->actor);
    }

    /**
     * The permission the operation needed, when the route checks a broader one (a transition of an order, the type of
     * an export job).
     */
    public function withPermission(string $permission): self
    {
        return new self($this->resource, $this->resourceId, $this->resourceLabel, $this->action, $this->before, $this->after, $this->summary, $permission, $this->actor);
    }

    /**
     * The actor of a part of an operation done outside the request that started it (a worker finishing an import).
     */
    public function by(AuditActor $actor): self
    {
        return new self($this->resource, $this->resourceId, $this->resourceLabel, $this->action, $this->before, $this->after, $this->summary, $this->permission, $actor);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function writtenBefore(): ?array
    {
        return $this->masked($this->before);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function writtenAfter(): ?array
    {
        return $this->masked($this->after);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function difference(array $before, array $after): array
    {
        $changedBefore = [];
        $changedAfter = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old === $new) {
                continue;
            }
            if (\array_key_exists($field, $before)) {
                $changedBefore[$field] = $old;
            }
            if (\array_key_exists($field, $after)) {
                $changedAfter[$field] = $new;
            }
        }

        return [$changedBefore, $changedAfter];
    }

    /**
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>|null
     */
    private function masked(?array $values): ?array
    {
        if (null === $values) {
            return null;
        }
        foreach ($this->resource->personal as $field) {
            if (\array_key_exists($field, $values)) {
                $values[$field] = self::PERSONAL_MARKER;
            }
        }

        return $values;
    }
}
