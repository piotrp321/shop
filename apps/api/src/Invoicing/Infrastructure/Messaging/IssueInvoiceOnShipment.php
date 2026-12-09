<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Messaging;

use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Ordering\Application\Event\OrderShipped;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Issues the invoice of a shipped order (D3) from the copy of the event in `notifications`, so a backlog of `events`
 * does not delay the document (docs/features/invoicing/spec.md, "Wystawienie i korekty"). The command is idempotent
 * from the state, so a repeated event issues nothing more. In Infrastructure: it subscribes to an event of Ordering,
 * which only this layer of Invoicing may know.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class IssueInvoiceOnShipment
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function __invoke(OrderShipped $event): void
    {
        $this->commandBus->dispatch(new IssueInvoiceForOrder($event->orderId));
    }
}
