<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Backoffice\Application\Audit\AuditEntryCursor;
use App\Backoffice\Application\Audit\AuditEntryFilter;
use App\Backoffice\Application\Audit\AuditEntryView;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * The reads of the audit trail (docs/features/audit-log/spec.md, "Odczyt"): keyset pages by (occurred_at, id) newest
 * first. A filter of the actor walks the index of the actor, one of the resource the index of the resource, any other
 * the index of the time.
 */
final readonly class DbalAuditEntries
{
    private const string TABLE = 'backoffice_audit_entry';
    private const string COLUMNS = 'id::text AS id, occurred_at, actor_type, actor_id, actor_name, actor_super_admin, permission, route,
        client_ip, correlation_id::text AS correlation_id, resource_type, resource_id, resource_label, action,
        before::text AS before, after::text AS after, summary::text AS summary';

    public function __construct(private Connection $connection, private BoundedCounter $counter)
    {
    }

    /**
     * @param \DateTimeImmutable|null $recordedBy only the entries recorded at or before it (the start of an export)
     *
     * @return list<AuditEntryView>
     */
    public function read(AuditEntryFilter $filter, ?AuditEntryCursor $after, ?\DateTimeImmutable $recordedBy, int $limit): array
    {
        [$conditions, $parameters, $types] = self::conditions($filter);
        if (null !== $after) {
            $conditions[] = '(occurred_at, id) < (:after_at, CAST(:after_id AS uuid))';
            $parameters['after_at'] = $after->at;
            $parameters['after_id'] = $after->id;
            $types['after_at'] = Types::DATETIMETZ_IMMUTABLE;
        }
        if (null !== $recordedBy) {
            $conditions[] = 'occurred_at <= :recorded_by';
            $parameters['recorded_by'] = $recordedBy;
            $types['recorded_by'] = Types::DATETIMETZ_IMMUTABLE;
        }
        $parameters['limit'] = $limit;
        $types['limit'] = Types::INTEGER;

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM '.self::TABLE
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .' ORDER BY '.self::TABLE.'.occurred_at DESC, '.self::TABLE.'.id DESC LIMIT :limit',
            $parameters,
            $types,
        );

        return array_map(self::view(...), $rows);
    }

    public function count(AuditEntryFilter $filter): BoundedCount
    {
        [$conditions, $parameters, $types] = self::conditions($filter);

        return $this->counter->count(self::TABLE, $conditions, $parameters, $types);
    }

    public function find(string $id): ?AuditEntryView
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM '.self::TABLE.' WHERE id = CAST(:id AS uuid)', ['id' => $id]);

        return false === $row ? null : self::view($row);
    }

    /**
     * @return array{list<string>, array<string, mixed>, array<string, string>}
     */
    private static function conditions(AuditEntryFilter $filter): array
    {
        $conditions = [];
        $parameters = [];
        $types = [];
        foreach (['actor_id' => $filter->actorId, 'resource_type' => $filter->resourceType, 'resource_id' => $filter->resourceId, 'action' => $filter->action] as $column => $value) {
            if (null !== $value) {
                $conditions[] = $column.' = :'.$column;
                $parameters[$column] = $value;
            }
        }
        if (null !== $filter->from) {
            $conditions[] = 'occurred_at >= :from';
            $parameters['from'] = $filter->from;
            $types['from'] = Types::DATETIMETZ_IMMUTABLE;
        }
        if (null !== $filter->until) {
            $conditions[] = 'occurred_at < :until';
            $parameters['until'] = $filter->until;
            $types['until'] = Types::DATETIMETZ_IMMUTABLE;
        }

        return [$conditions, $parameters, $types];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function view(array $row): AuditEntryView
    {
        \assert(\is_string($row['id']) && \is_string($row['occurred_at']) && \is_string($row['actor_type']) && \is_string($row['actor_name'])
            && \is_bool($row['actor_super_admin']) && \is_string($row['resource_type']) && \is_string($row['resource_id']) && \is_string($row['action']));

        return new AuditEntryView(
            $row['id'],
            new \DateTimeImmutable($row['occurred_at']),
            $row['actor_type'],
            self::text($row['actor_id']),
            $row['actor_name'],
            $row['actor_super_admin'],
            self::text($row['permission']),
            self::text($row['route']),
            self::text($row['client_ip']),
            self::text($row['correlation_id']),
            $row['resource_type'],
            $row['resource_id'],
            self::text($row['resource_label']),
            $row['action'],
            self::json($row['before']),
            self::json($row['after']),
            self::json($row['summary']),
        );
    }

    private static function text(mixed $value): ?string
    {
        \assert(null === $value || \is_string($value));

        return $value;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function json(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }
        \assert(\is_string($value));
        $data = json_decode($value, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        /** @var array<string, mixed> $data */
        return $data;
    }
}
