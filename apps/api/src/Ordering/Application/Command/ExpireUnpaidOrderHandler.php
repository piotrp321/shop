<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Domain\OrderModifiedConcurrently;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Cancels an unpaid order once its deadline and the window for the webhooks have passed, by UnpaidOrderExpiration in the
 * transaction of command.bus: the delayed message of the placement. A message that came too early is sent again for a
 * second after the expiry; a version conflict (the order paid meanwhile) is thrown, and Messenger retries the message,
 * which then sees the paid order.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ExpireUnpaidOrderHandler
{
    public function __construct(private UnpaidOrderExpiration $expiration)
    {
    }

    /**
     * @throws OrderModifiedConcurrently the order changed meanwhile; Messenger retries the message
     */
    public function __invoke(ExpireUnpaidOrder $command): void
    {
        $this->expiration->expire($command->orderId);
    }
}
