<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Domain\OrderModifiedConcurrently;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Cancels an overdue unpaid order by the same UnpaidOrderExpiration as ExpireUnpaidOrder, in the transaction of
 * command.bus, and tells the console whether it did: a paid or cancelled order (also one the delayed message or a
 * payment changed while the command waited for its lock) is left as it is.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ExpireOverdueOrderHandler
{
    public function __construct(private UnpaidOrderExpiration $expiration)
    {
    }

    /**
     * @return bool whether the order was cancelled now
     *
     * @throws OrderModifiedConcurrently the order changed meanwhile; the console retries it once
     */
    public function __invoke(ExpireOverdueOrder $command): bool
    {
        return $this->expiration->expire($command->orderId);
    }
}
