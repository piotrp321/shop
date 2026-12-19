<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The commands of the contexts, dispatched as the API dispatches them (docs/features/demo-traffic/spec.md, D1): every
 * rule, lock, event and e-mail of the real path applies.
 */
final class Buses
{
    use HandleTrait {
        handle as private handleOnBus;
    }

    public function __construct(
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
    ) {
    }

    public function command(object $command): mixed
    {
        $this->messageBus = $this->commandBus;

        return $this->handleOnBus($command);
    }

    public function query(object $query): mixed
    {
        $this->messageBus = $this->queryBus;

        return $this->handleOnBus($query);
    }
}
