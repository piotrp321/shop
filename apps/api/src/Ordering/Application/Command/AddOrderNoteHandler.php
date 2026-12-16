<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\OrderNotes;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNote;
use App\Ordering\Domain\OrderNoteLimitReached;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Adds an internal note to an order (docs/features/admin-tools/spec.md, N1–N4): under the lock of the notes of the
 * order the notes are counted and the note is written, so two writers at 499 notes add one note and the other gets
 * the limit. The order itself is only read: its version stays.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class AddOrderNoteHandler
{
    public function __construct(
        private OrderRepository $orders,
        private OrderNotes $notes,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws OrderNotFound         also for an id that is no UUID
     * @throws InvalidOrderInput     the text breaks the rule of notes
     * @throws OrderNoteLimitReached
     */
    public function __invoke(AddOrderNote $command): BackofficeOrderView
    {
        try {
            $orderId = OrderId::fromString($command->orderId);
        } catch (\InvalidArgumentException) {
            throw new OrderNotFound();
        }
        $this->notes->lock($orderId);
        $order = $this->orders->get($orderId);
        $now = $this->clock->now();

        $this->notes->add(OrderNote::write(Uuid::v7()->toRfc4122(), $orderId, $command->text, $command->staffId, $command->staffUsername, $this->notes->count($orderId), $now));

        $this->audit->record(AuditChange::action(OrderingAudit::order(), $orderId->toString(), $order->number()->toString(), 'note_added', null, ['note' => $command->text]));

        return BackofficeOrderView::of($order, $now);
    }
}
