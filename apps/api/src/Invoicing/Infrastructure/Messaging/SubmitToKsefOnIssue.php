<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Messaging;

use App\Invoicing\Application\Command\SubmitToKsef;
use App\Invoicing\Domain\InvoiceIssued;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every issued document goes to KSeF (docs/features/invoicing/spec.md, "KSeF"), whichever command issued it. The
 * command does nothing for a document that is not queued (KSeF off, a correction waiting), and a repeated event sends
 * nothing twice.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class SubmitToKsefOnIssue
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function __invoke(InvoiceIssued $event): void
    {
        $this->commandBus->dispatch(new SubmitToKsef($event->invoiceId));
    }
}
