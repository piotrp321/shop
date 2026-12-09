<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Domain\BillingProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Idempotent: a customer without details stays without them. The removal is written with the current moment, so an
 * order placed before it and processed after it does not bring the details back.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RemoveBillingDetailsHandler
{
    public function __construct(private BillingProfileRepository $profiles, private Clock $clock)
    {
    }

    public function __invoke(RemoveBillingDetails $command): void
    {
        $this->profiles->forget($command->customerId, $this->clock->now());
    }
}
