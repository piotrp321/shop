<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Messaging;

use App\Invoicing\Application\Command\CheckKsefStatus;
use App\Invoicing\Application\Command\SubmitToKsef;
use App\Invoicing\Application\Port\KsefQueue;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Infrastructure\Ksef\FakeKsefGateway;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Sends the messages of KSeF on command.bus; the routing puts them on the Doctrine transport `scheduled`, on the
 * connection of the caller's transaction, so a rolled back change of state leaves no message. The check waits a second
 * longer than the fake processes a sending (the transport rounds the delay up to the second).
 */
final readonly class MessengerKsefQueue implements KsefQueue
{
    private const int CHECK_DELAY_MS = (FakeKsefGateway::PROCESSING_SECONDS + 1) * 1000;

    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function submit(InvoiceId $id): void
    {
        $this->commandBus->dispatch(new SubmitToKsef($id->toString()));
    }

    public function checkStatus(InvoiceId $id): void
    {
        $this->commandBus->dispatch(new CheckKsefStatus($id->toString()), [new DelayStamp(self::CHECK_DELAY_MS)]);
    }
}
