<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Shared\Application\Audit\AuditActor;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Infrastructure\Observability\CorrelationId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Writes an entry of `backoffice_audit_entry` with the connection of the operation, inside its open transaction
 * (docs/features/audit-log/spec.md, "Zapis (D2)"): a failed insert fails the operation, a rolled-back operation leaves
 * no entry. A DBAL insert rather than a record (apps/api/CLAUDE.md, "Jawne wyjątki"): the entry is written into the
 * transaction of any module, whatever its unit of work holds.
 */
final readonly class DbalAuditTrail implements AuditTrail
{
    private const int LABEL_LENGTH = 255;

    public function __construct(
        private Connection $connection,
        private AuditContext $context,
        private CorrelationId $correlationId,
        private ClockInterface $clock,
    ) {
    }

    public function record(AuditChange $change): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException(\sprintf('The audit entry of %s %s is written outside a transaction.', $change->resource->type, $change->action));
        }
        if ($change->changesNothing()) {
            $this->noChange();

            return;
        }
        $actor = $change->actor ?? $this->context->actor() ?? AuditActor::system();
        $fromRequest = null === $change->actor && null !== $this->context->actor();
        $correlation = $this->correlationId->current();
        $before = $change->writtenBefore();
        $after = $change->writtenAfter();

        $this->connection->insert('backoffice_audit_entry', [
            'id' => Uuid::v7()->toRfc4122(),
            'occurred_at' => $this->clock->now(),
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'actor_name' => mb_substr($actor->name, 0, self::LABEL_LENGTH),
            'actor_super_admin' => $actor->superAdmin,
            'permission' => $change->permission ?? ($fromRequest ? $this->context->permission() : null),
            'route' => $fromRequest ? $this->context->route() : null,
            'client_ip' => $fromRequest ? $this->context->clientIp() : null,
            'correlation_id' => null !== $correlation && Uuid::isValid($correlation) ? $correlation : null,
            'resource_type' => $change->resource->type,
            'resource_id' => $change->resourceId,
            'resource_label' => null === $change->resourceLabel ? null : mb_substr($change->resourceLabel, 0, self::LABEL_LENGTH),
            'action' => $change->action,
            'before' => null === $before ? null : json_encode($before, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'after' => null === $after ? null : json_encode($after, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'summary' => null === $change->summary ? null : json_encode($change->summary, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
        ], ['occurred_at' => Types::DATETIMETZ_IMMUTABLE, 'actor_super_admin' => Types::BOOLEAN]);
        $this->context->recorded();
    }

    public function noChange(): void
    {
        $this->context->recorded();
    }
}
