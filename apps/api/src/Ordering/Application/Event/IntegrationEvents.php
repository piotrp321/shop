<?php

declare(strict_types=1);

namespace App\Ordering\Application\Event;

use App\Ordering\Domain\OrderPlaced as OrderPlacedInOrdering;
use App\Ordering\Domain\OrderReturned as OrderReturnedInOrdering;
use App\Ordering\Domain\OrderShipped as OrderShippedInOrdering;
use App\Shared\Domain\Event\DomainEvent;

/**
 * The events of the order aggregate as Ordering publishes them: its OrderPlaced, OrderShipped and OrderReturned as the
 * integration contracts of this namespace, any other event as it is.
 */
final class IntegrationEvents
{
    /**
     * @param list<DomainEvent> $events
     *
     * @return list<DomainEvent>
     */
    public static function translate(array $events): array
    {
        $published = [];
        foreach ($events as $event) {
            $published[] = match (true) {
                $event instanceof OrderPlacedInOrdering => OrderPlaced::from($event),
                $event instanceof OrderShippedInOrdering => OrderShipped::from($event),
                $event instanceof OrderReturnedInOrdering => OrderReturned::from($event),
                default => $event,
            };
        }

        return $published;
    }
}
