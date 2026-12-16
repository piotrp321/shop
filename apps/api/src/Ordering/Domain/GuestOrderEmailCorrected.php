<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * Staff corrected the e-mail address of a paid guest order, which got a new access token
 * (docs/features/order-edit/spec.md, E10). `position` is that of the correction in the history of the details: the
 * link goes once per correction, so a later correction sends it again. Carries neither the token nor the address.
 */
final readonly class GuestOrderEmailCorrected implements DomainEvent
{
    public function __construct(public string $orderId, public int $position, public \DateTimeImmutable $occurredAt)
    {
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
