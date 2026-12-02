<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure;

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What the adapters of the dashboard share: a question to another module through the query bus, the one dependency
 * between the modules; a failure of the handler reaches the caller as the handler threw it.
 */
trait AsksQueryBus
{
    private static function ask(MessageBusInterface $queryBus, object $query): mixed
    {
        $envelope = $queryBus->dispatch($query);
        $handled = $envelope->last(HandledStamp::class);
        if (!$handled instanceof HandledStamp) {
            throw new \LogicException(\sprintf('No handler answered %s on the query bus.', $query::class));
        }

        return $handled->getResult();
    }
}
