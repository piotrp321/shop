<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Messaging;

use App\Invoicing\Application\Command\RememberBillingDetails;
use App\Ordering\Application\Event\OrderPlaced;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Remembers the billing details of a placed order (docs/features/invoicing/spec.md, F4) from the copy of the event in
 * `events`: nothing waits for them before the next purchase. In Infrastructure: it subscribes to an event of Ordering,
 * which only this layer of Invoicing may know.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class RememberBillingDetailsOnPlacement
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function __invoke(OrderPlaced $event): void
    {
        $this->commandBus->dispatch(new RememberBillingDetails($event->orderId));
    }
}
