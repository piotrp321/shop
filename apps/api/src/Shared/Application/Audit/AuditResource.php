<?php

declare(strict_types=1);

namespace App\Shared\Application\Audit;

/**
 * A type of resource of the audit trail with its explicit list of audit fields (docs/features/audit-log/spec.md,
 * "Zawartość wpisu (D4)"). Each module declares its types next to the code that records them; an entry with a field
 * outside the list is refused (AuditChange), so the functional test of every audited route checks the list. A field of
 * a customer's personal data is on $personal too and is written only as a marker of a change.
 */
final readonly class AuditResource
{
    private const string TYPE_PATTERN = '/^[a-z][a-z_]{0,31}$/';

    /**
     * @param list<string> $fields
     * @param list<string> $personal a subset of $fields
     */
    public function __construct(
        public string $type,
        public array $fields,
        public array $personal = [],
    ) {
        if (1 !== preg_match(self::TYPE_PATTERN, $type)) {
            throw new \LogicException(\sprintf('The audit resource type "%s" is not a lowercase name of up to 32 characters.', $type));
        }
        if ([] !== array_diff($personal, $fields)) {
            throw new \LogicException(\sprintf('The personal fields of the audit resource %s are not all its fields.', $type));
        }
    }

    /**
     * @param array<string, mixed>|null $values
     */
    public function assertFields(?array $values): void
    {
        $unknown = null === $values ? [] : array_diff(array_keys($values), $this->fields);
        if ([] !== $unknown) {
            throw new \LogicException(\sprintf('The audit entry of %s has fields outside its list: %s.', $this->type, implode(', ', $unknown)));
        }
    }
}
