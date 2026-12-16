<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Audit;

use App\Shared\Application\Audit\AuditActor;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the audit trail knows about the panel request being handled (docs/features/audit-log/spec.md, "Jeden
 * mechanizm"): the staff member, the permission of the route, the route and the client address, set by
 * AuditRequestSubscriber once the access check passed, and how many entries the request wrote or confirmed as not
 * needed (AuditTrail::noChange()). Reset after each
 * request and message (FrankenPHP worker mode, `messenger:consume`).
 */
final class AuditContext implements ResetInterface
{
    private ?AuditActor $actor = null;
    private ?string $permission = null;
    private ?string $route = null;
    private ?string $clientIp = null;
    private int $entries = 0;

    public function start(AuditActor $actor, ?string $permission, string $route, ?string $clientIp): void
    {
        $this->actor = $actor;
        $this->permission = $permission;
        $this->route = $route;
        $this->clientIp = $clientIp;
        $this->entries = 0;
    }

    public function actor(): ?AuditActor
    {
        return $this->actor;
    }

    public function permission(): ?string
    {
        return $this->permission;
    }

    public function route(): ?string
    {
        return $this->route;
    }

    public function clientIp(): ?string
    {
        return $this->clientIp;
    }

    public function recorded(): void
    {
        ++$this->entries;
    }

    public function entries(): int
    {
        return $this->entries;
    }

    public function reset(): void
    {
        $this->actor = null;
        $this->permission = null;
        $this->route = null;
        $this->clientIp = null;
        $this->entries = 0;
    }
}
