<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Inventory;

use App\Catalog\Application\Query\GetVariants;
use App\Inventory\Application\Command\ReceiveStock;
use App\Inventory\Application\Query\GetWarehouse;
use App\Ordering\Application\Port\ReturnedStock;
use App\Ordering\Application\Port\ReturnedVariantMissing;
use App\Ordering\Application\Port\ReturnedWarehouseMissing;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\StaffActor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The return received through Inventory's ReceiveStock on command.bus, nested in the transaction of RestockReturn.
 * Inventory is asked first (GetWarehouse on query.bus) whether the warehouse exists, then
 * Catalog (GetVariants, one read for all lines) whether every variant still exists: Inventory refuses a deleted one
 * with its own VariantNotFound (404, in its domain, which Ordering cannot catch), so the restock is refused before any
 * receipt, naming every missing variant; an unknown warehouse is refused the same way. The receipts go in the
 * ascending order of the variants (the order Inventory locks stock in), each keyed return:<return>:<variant> with the note "Zwrot <sequence> zamówienia <number>"; any failure of
 * Inventory is thrown as it is.
 */
final readonly class CommandBusReturnedStock implements ReturnedStock
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    public function receive(OrderReturnId $returnId, int $sequence, OrderNumber $number, string $warehouseId, array $lines, StaffActor $staff): void
    {
        if (null === $this->queryBus->dispatch(new GetWarehouse($warehouseId))->last(HandledStamp::class)?->getResult()) {
            throw new ReturnedWarehouseMissing();
        }
        usort($lines, static fn (ReturnedQuantity $a, ReturnedQuantity $b): int => strcmp($a->variantId->toString(), $b->variantId->toString()));
        $variants = $this->queryBus->dispatch(new GetVariants(array_map(static fn (ReturnedQuantity $line): string => $line->variantId->toString(), $lines)))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($variants));
        $missing = [];
        foreach ($lines as $line) {
            if (!isset($variants[$line->variantId->toString()])) {
                $missing[] = $line->variantId->toString();
            }
        }
        if ([] !== $missing) {
            throw new ReturnedVariantMissing($missing);
        }
        foreach ($lines as $line) {
            $this->commandBus->dispatch(ReceiveStock::byStaff(
                $line->variantId->toString(),
                $warehouseId,
                $line->quantity,
                \sprintf('return:%s:%s', $returnId->toString(), $line->variantId->toString()),
                \sprintf('Zwrot %d zamówienia %s', $sequence, $number->toString()),
                $staff->staffId(),
                $staff->username(),
            ));
        }
    }
}
