<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\ReturnedStock;
use App\Ordering\Application\Port\ReturnedVariantMissing;
use App\Ordering\Application\Port\ReturnedWarehouseMissing;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ReturnNotRestockable;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\VariantId;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Puts the goods of a return of an order back on the stock for a staff member in the transaction of command.bus: the
 * lock of the order, its version, the rule of the domain (once per return, the quantities of its lines), the receipts of
 * Inventory (nested, before the save, so its flush has nothing of Ordering) and the order. Locks are taken in one
 * order (the order, then the stock), like a shipment; a second restock waits for the lock and is refused by the
 * version or by the domain, so no piece is received twice. Any failure rolls everything back. No event, no email.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RestockReturnHandler
{
    public function __construct(
        private OrderRepository $orders,
        private ReturnedStock $stock,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws OrderNotFound             also for an id that is no UUID
     * @throws OrderModifiedConcurrently the version is not the stored one
     * @throws ReturnNotRestockable
     * @throws InvalidOrderInput         the quantities or the note break their rules
     * @throws ReturnedVariantMissing    a variant to restock is no longer in the catalogue
     * @throws ReturnedWarehouseMissing  the warehouse does not exist
     */
    public function __invoke(RestockReturn $command): BackofficeOrderView
    {
        $order = StaffOrderLock::lock($this->orders, $command->orderId, $command->expectedVersion);
        $staff = StaffActor::of($command->staffId, $command->staffUsername);
        $now = $this->clock->now();

        try {
            $returnId = OrderReturnId::fromString($command->returnId);
        } catch (\InvalidArgumentException) {
            throw new ReturnNotRestockable();
        }
        $restock = $order->restockReturn(
            $staff,
            $returnId,
            ReturnLine::quantities($command->lines),
            $command->note,
            $now,
        );
        $return = $order->returnOf($returnId);
        \assert(null !== $return);
        $taken = [];
        foreach ($restock->quantities() as $variantId => $quantity) {
            $taken[] = new ReturnedQuantity(VariantId::fromString($variantId), $quantity);
        }
        // Also with nothing to take, so an unknown warehouse is refused like with lines to receive (Z1).
        try {
            $this->stock->receive($returnId, $return->sequence(), $order->number(), $command->warehouseId, $taken, $staff);
        } catch (ReturnedVariantMissing $missing) {
            // Nothing was received; the refusal names the lines for the staff member to set to 0.
            $names = [];
            foreach ($order->lines() as $line) {
                if (\in_array($line->variantId()->toString(), $missing->variantIds, true)) {
                    $names[] = '' === $line->variantLabel() ? $line->productName() : \sprintf('%s (%s)', $line->productName(), $line->variantLabel());
                }
            }
            throw new ReturnedVariantMissing($missing->variantIds, $names);
        }
        $this->orders->save($order);
        $after = ['returnId' => $returnId->toString(), 'warehouseId' => $command->warehouseId];
        if (null !== $command->note) {
            $after['note'] = $command->note;
        }
        $this->audit->record(AuditChange::action(OrderingAudit::order(), $order->id()->toString(), $order->number()->toString(), 'return_restocked', null, $after)->withSummary(['pieces' => array_sum(array_map(static fn (ReturnedQuantity $quantity): int => $quantity->quantity, $taken))]));

        return BackofficeOrderView::of($this->orders->get($order->id()), $now);
    }
}
