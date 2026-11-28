<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Messaging;

use App\Catalog\Application\Command\CutSitemap;
use App\Catalog\Application\Port\SitemapCutRequests;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sends the message on command.bus; the routing puts it on the Doctrine transport `jobs`, which the worker
 * `worker-commands` consumes, so the cut runs outside the request.
 */
final readonly class MessengerSitemapCutRequests implements SitemapCutRequests
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function request(\DateTimeImmutable $requestedAt): void
    {
        $this->commandBus->dispatch(new CutSitemap($requestedAt));
    }
}
