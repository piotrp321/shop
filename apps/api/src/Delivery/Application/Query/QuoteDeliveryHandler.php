<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

use App\Delivery\Domain\DeliveryMethod;
use App\Delivery\Domain\DeliveryMethodOrder;
use App\Delivery\Domain\DeliveryMethodRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the active methods (at most about 20 rows along the index of the active ones) without a lock, so it is a plain
 * read inside the transaction of a placement too (A7).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class QuoteDeliveryHandler
{
    public function __construct(private DeliveryMethodRepository $methods)
    {
    }

    public function __invoke(QuoteDelivery $query): DeliveryQuoteView
    {
        return new DeliveryQuoteView(array_map(
            static fn (DeliveryMethod $method): DeliveryOptionView => new DeliveryOptionView(
                $method->id()->toString(),
                $method->name()->toString(),
                $method->description()->toString(),
                $method->trackingUrlTemplate()?->toString(),
                $method->price()->gross(),
                $method->freeFrom()?->gross(),
                $method->kind()->value,
            ),
            DeliveryMethodOrder::sort($this->methods->active()),
        ));
    }
}
