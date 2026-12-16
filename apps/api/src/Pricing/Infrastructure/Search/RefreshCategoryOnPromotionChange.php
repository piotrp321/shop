<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Search;

use App\Catalog\Application\Command\RefreshCategoryPrices;
use App\Pricing\Domain\Promotion\CategoryPromotionPricesChanged;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Starts the price refresh of the subtree in Catalog (a run of batches on `jobs` that fans the products out to
 * `indexing`, R9). Each event starts its own run: a redelivered event refreshes the subtree once more, which is
 * harmless.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class RefreshCategoryOnPromotionChange
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function __invoke(CategoryPromotionPricesChanged $event): void
    {
        $this->commandBus->dispatch(new RefreshCategoryPrices($event->categoryId));
    }
}
