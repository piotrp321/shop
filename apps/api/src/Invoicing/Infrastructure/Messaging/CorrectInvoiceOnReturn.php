<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Messaging;

use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Ordering\Application\Event\OrderReturned;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Corrects the invoice of a returned order (F9) from the copy of the event in `notifications`, like the issue on the
 * shipment (IssueInvoiceOnShipment). The command is idempotent from the state, so a repeated event corrects nothing
 * more, and a return handled before the shipment issues the invoice too. In Infrastructure: it subscribes to an event
 * of Ordering, which only this layer of Invoicing may know.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class CorrectInvoiceOnReturn
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function __invoke(OrderReturned $event): void
    {
        $this->commandBus->dispatch(new CorrectInvoiceForReturn($event->orderId));
    }
}
