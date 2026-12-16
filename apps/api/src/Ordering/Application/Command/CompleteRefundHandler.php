<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\SalesHours;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\RefundNotPending;
use App\Ordering\Domain\StaffActor;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Marks the refund of an order completed for a staff member in the transaction of command.bus: the lock of the order,
 * its version, the completion of the domain and the save, then the refund is added to the sales of its hour
 * (docs/features/sales-reports/spec.md). No event and no history entry: the status stays.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CompleteRefundHandler
{
    public function __construct(
        private OrderRepository $orders,
        private Clock $clock,
        private SalesHours $sales,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws OrderNotFound             also for an id that is no UUID
     * @throws OrderModifiedConcurrently the version is not the stored one
     * @throws RefundNotPending
     * @throws InvalidOrderInput         the note breaks its rules
     */
    public function __invoke(CompleteRefund $command): BackofficeOrderView
    {
        $order = StaffOrderLock::lock($this->orders, $command->orderId, $command->expectedVersion);
        $now = $this->clock->now();

        $returnId = self::returnId($command->returnId);
        $order->completeRefund(StaffActor::of($command->staffId, $command->staffUsername), $command->note, $now, $returnId);
        $this->orders->save($order);
        $this->sales->addRefund($order->id(), $returnId);
        $refund = null === $returnId ? $order->refund() : $order->returnOf($returnId)?->refund();
        \assert(null !== $refund);
        $after = ['refundState' => 'completed', 'refundAmount' => $refund->amount()->amount()];
        if (null !== $returnId) {
            $after['returnId'] = $returnId->toString();
        }
        if (null !== $command->note) {
            $after['note'] = $command->note;
        }
        $this->audit->record(AuditChange::action(OrderingAudit::order(), $order->id()->toString(), $order->number()->toString(), 'refund_completed', ['refundState' => 'pending'], $after));

        return BackofficeOrderView::of($this->orders->get($order->id()), $now);
    }

    /**
     * @throws RefundNotPending an id that is no UUID names no return
     */
    private static function returnId(?string $returnId): ?OrderReturnId
    {
        if (null === $returnId) {
            return null;
        }
        try {
            return OrderReturnId::fromString($returnId);
        } catch (\InvalidArgumentException) {
            throw new RefundNotPending();
        }
    }
}
